import logging
import re
from fastapi import FastAPI, HTTPException, UploadFile, File
from models import (
    EmbedRequest, EmbedResponse,
    GenerateRequest, GenerateResponse,
    NoteEnrichmentRequest, NoteEnrichmentResponse,
    SemanticPlanRequest, SemanticPlanResponse,
    RetrieveRequest,
    AskRequest, AskResponse,
)
from utils import (
    MODEL_PROVIDER,
    LLM_MODEL,
    EMBED_MODEL,
    call_ollama_embedding, call_ollama_llm,
    call_ollama_note_enrichment,
    plan_semantic_sections,
    get_db_conn,
)

app = FastAPI(title="CloudNotes AI Service", version="0.2")
logging.basicConfig(level=logging.INFO)


def embed_texts(inputs: list[str]) -> list[list[float]]:
    return call_ollama_embedding(inputs)


def generate_text(req) -> tuple[str, str]:
    return call_ollama_llm(req)


@app.post("/v1/chat/completions")
def chat_completions(req: dict):
    """
    OpenAI-compatible passthrough with Intelligence Boosting.
    """
    try:
        messages = req.get("messages", [])
        
        from types import SimpleNamespace
        pseudo_req = SimpleNamespace(
            model=req.get("model"),
            messages=messages,
            temperature=req.get("temperature", 0.0),
            max_tokens=req.get("max_tokens", 4096)
        )
        
        content, model_used = generate_text(pseudo_req)
        
        return {
            "id": "chatcmpl-proxy",
            "object": "chat.completion",
            "created": 123456789,
            "model": model_used,
            "choices": [{
                "index": 0,
                "message": {"role": "assistant", "content": content},
                "finish_reason": "stop"
            }]
        }
    except Exception as e:
        logging.error(f"LLM call failed: {str(e)}")
        raise HTTPException(500, f"LLM Proxy Error: {str(e)}")


@app.get("/healthz")
def healthz():
    return {"status": "ok", "provider": MODEL_PROVIDER}


@app.post("/embed", response_model=EmbedResponse)
@app.post("/api/embed", response_model=EmbedResponse)
def embed(req: EmbedRequest):
    raw_input = req.input if req.input else req.prompt
    inputs = raw_input if isinstance(raw_input, list) else [raw_input]
    if not inputs or not inputs[0]:
        raise HTTPException(400, "Empty input")
    try:
        embeddings = embed_texts(inputs)
        return EmbedResponse(embeddings=embeddings, model=EMBED_MODEL)
    except Exception as e:
        logging.exception("embed failed")
        raise HTTPException(500, str(e))


@app.post("/generate", response_model=GenerateResponse)
def generate(req: GenerateRequest):
    try:
        text, model_used = generate_text(req)
        return GenerateResponse(text=text, provider=MODEL_PROVIDER, model=model_used)
    except Exception as e:
        logging.exception("generate failed")
        raise HTTPException(500, str(e))


@app.post("/note-enrichment", response_model=NoteEnrichmentResponse)
@app.post("/api/note-enrichment", response_model=NoteEnrichmentResponse)
def note_enrichment(req: NoteEnrichmentRequest):
    if not req.content.strip():
        raise HTTPException(400, "Empty content")
    try:
        result = call_ollama_note_enrichment(
            title=req.title or "Untitled note",
            content=req.content,
            max_summary_sentences=req.max_summary_sentences or 3,
            max_topics=req.max_topics or 5,
            max_keywords=req.max_keywords or 12,
            max_tags=req.max_tags or 6,
            suggest_title=req.suggest_title,
        )
        return NoteEnrichmentResponse(**result)
    except Exception as e:
        logging.exception("note enrichment failed")
        raise HTTPException(500, str(e))


@app.post("/semantic-plan", response_model=SemanticPlanResponse)
def semantic_plan(req: SemanticPlanRequest):
    if not req.units:
        raise HTTPException(400, "At least one source unit is required")
    try:
        sections, model = plan_semantic_sections(req.units, req.max_sections or 8)
        return SemanticPlanResponse(sections=sections, model=model)
    except Exception as e:
        logging.exception("semantic planning failed")
        raise HTTPException(500, str(e))


@app.post("/v1/extract-pdf")
async def extract_pdf(file: UploadFile = File(...)):
    """
    Extract PDF text using layout-aware blocks, with OCR for pages that do
    not contain a meaningful text layer.
    """
    try:
        import io

        import pymupdf
        import pytesseract
        from PIL import Image

        content = await file.read()
        document = pymupdf.open(stream=content, filetype="pdf")
        page_texts = []
        ocr_pages = []
        heading_lines = []
        font_sizes = []

        for page_number, page in enumerate(document, start=1):
            blocks = page.get_text("blocks", sort=True)
            text = "\n".join(block[4].strip() for block in blocks if block[4].strip())
            layout = page.get_text("dict", sort=True)
            for block_index, block in enumerate(layout.get("blocks", [])):
                for line_index, line in enumerate(block.get("lines", [])):
                    spans = [span for span in line.get("spans", []) if span.get("text", "").strip()]
                    if not spans:
                        continue
                    line_text = "".join(span["text"] for span in spans).strip()
                    if not line_text:
                        continue
                    max_size = max(float(span.get("size", 0)) for span in spans)
                    is_bold = any("bold" in str(span.get("font", "")).lower() for span in spans)
                    font_sizes.extend(float(span.get("size", 0)) for span in spans)
                    heading_lines.append({
                        "text": line_text,
                        "page": page_number,
                        "font_size": max_size,
                        "is_bold": is_bold,
                        "block_index": block_index,
                        "line_index": line_index,
                        "y0": float((line.get("bbox") or [0, 0, 0, 0])[1]),
                        "y1": float((line.get("bbox") or [0, 0, 0, 0])[3]),
                    })

            # OCR only pages without a usable text layer. This preserves fast
            # extraction for digital PDFs while supporting scans and slide decks.
            if len("".join(text.split())) < 40:
                pixmap = page.get_pixmap(matrix=pymupdf.Matrix(2, 2), alpha=False)
                image = Image.open(io.BytesIO(pixmap.tobytes("png")))
                ocr_text = pytesseract.image_to_string(image).strip()
                if len("".join(ocr_text.split())) > len("".join(text.split())):
                    text = ocr_text
                    ocr_pages.append(page_number)

            page_texts.append(text)

        document.close()
        text = "\n\n".join(page_text for page_text in page_texts if page_text.strip()).strip()
        sorted_sizes = sorted(size for size in font_sizes if size > 0)
        median_size = sorted_sizes[len(sorted_sizes) // 2] if sorted_sizes else 0
        grouped_heading_lines = []
        for line in heading_lines:
            previous = grouped_heading_lines[-1] if grouped_heading_lines else None
            same_style = previous and (
                previous["page"] == line["page"]
                and previous["block_index"] == line["block_index"]
                and previous["is_bold"] == line["is_bold"]
                and abs(previous["font_size"] - line["font_size"]) < 0.2
            )
            is_wrapped_line = same_style and line["y0"] - previous["y1"] <= max(line["font_size"] * 1.8, 16)
            if is_wrapped_line:
                previous["text"] += " " + line["text"]
                previous["y1"] = line["y1"]
                continue

            grouped_heading_lines.append(dict(line))

        heading_candidates = []
        seen_headings = set()
        for line in grouped_heading_lines:
            candidate = " ".join(line["text"].split())
            words = candidate.split()
            letters = "".join(character for character in candidate if character.isalpha())
            if not candidate or len(words) > 14 or len(candidate) > 140 or candidate.endswith("."):
                continue
            score = 0
            if re.match(r"^(?:\d+(?:\.\d+)*|[IVXLC]{1,6}|chapter|section)\b", candidate, re.IGNORECASE):
                score += 2
            if median_size and line["font_size"] >= median_size * 1.2:
                score += 2
            if line["is_bold"]:
                score += 1
            if letters and candidate == candidate.upper():
                score += 1
            if score < 3:
                continue
            key = candidate.casefold()
            if key in seen_headings:
                continue
            seen_headings.add(key)

            # Layout is the primary hierarchy signal. Numbering refines that
            # signal when present, but documents without numbered headings
            # remain fully supported.
            level = 4
            if median_size and line["font_size"] >= median_size * 1.45:
                level = 1
            elif median_size and line["font_size"] >= median_size * 1.2:
                level = 2
            elif line["is_bold"]:
                level = 3

            number_match = re.match(r"^(\d+(?:\.\d+)*)[.)]?\s+", candidate)
            if number_match:
                number_depth = number_match.group(1).count(".") + 1
                level = max(level, min(4, number_depth + 1))

            heading_candidates.append({
                "text": candidate,
                "page": line["page"],
                "score": score,
                "level": level,
            })

        if len("".join(text.split())) < 40:
            # PyMuPDF covers the common case, but retain pypdf as a fallback
            # for PDFs with unusual text encodings.
            from pypdf import PdfReader

            reader = PdfReader(io.BytesIO(content))
            fallback_text = "\n".join((page.extract_text() or "") for page in reader.pages).strip()
            if len("".join(fallback_text.split())) > len("".join(text.split())):
                text = fallback_text

        return {
            "text": text,
            "page_count": len(page_texts),
            "method": "pymupdf+ocr" if ocr_pages else "pymupdf",
            "ocr_pages": ocr_pages,
            "heading_candidates": heading_candidates,
        }
    except Exception as e:
        logging.error(f"PDF extraction failed: {str(e)}")
        raise HTTPException(500, f"PDF Extraction Error: {str(e)}")


@app.post("/retrieve")
def retrieve(req: RetrieveRequest):
    if not req.embedding:
        raise HTTPException(400, "Embedding must be a non-empty list")
    limit = req.limit or 5
    emb_literal = "ARRAY[" + ",".join(map(str, req.embedding)) + "]::vector"
    
    user_filter = ""
    params = [limit]
    if req.user_id is not None:
        user_filter = "WHERE (metadata->>'user_id')::int = %s"
        params = [req.user_id, limit]

    sql = f"""
        SELECT id, note_id, chunk_index, chunk_text, metadata
        FROM note_vectors
        {user_filter}
        ORDER BY embedding <-> {emb_literal}
        LIMIT %s;
    """
    try:
        conn = get_db_conn()
        cur  = conn.cursor()
        cur.execute(sql, params)
        rows = cur.fetchall()
        cur.close()
        conn.close()
        return {"results": rows}
    except Exception as e:
        logging.exception("pg retrieve failed")
        raise HTTPException(500, str(e))


def select_diverse_note_chunks(rows: list[dict], note_limit: int) -> tuple[list[dict], list[int]]:
    """
    Keep one best-matching chunk per note so a single long note cannot consume
    the entire answer context.
    """
    selected_chunks = []
    selected_note_ids = []
    selected_ids = set()

    for raw_row in rows:
        row = dict(raw_row)
        note_id = int(row["note_id"])

        if note_id in selected_ids:
            continue
        if len(selected_note_ids) >= note_limit:
            break

        row["retrieval"] = "semantic"
        selected_chunks.append(row)
        selected_note_ids.append(note_id)
        selected_ids.add(note_id)

    return selected_chunks, selected_note_ids


def fetch_direct_graph_neighbors(user_id: int, seed_note_ids: list[int], limit: int = 2) -> list[dict]:
    """
    Expand only direct, high-confidence graph edges from the semantic seed
    notes. Second-hop nodes stay in the visual graph, but are too indirect for
    default answer grounding.
    """
    if not seed_note_ids:
        return []

    sql = """
        WITH direct_edges AS (
            SELECT
                CASE
                    WHEN source_note_id = ANY(%s) THEN source_note_id
                    ELSE target_note_id
                END AS seed_note_id,
                CASE
                    WHEN source_note_id = ANY(%s) THEN target_note_id
                    ELSE source_note_id
                END AS neighbor_note_id,
                score,
                relationship_type,
                explanation,
                COALESCE(is_pinned, false) AS is_pinned,
                COALESCE(is_manual, false) AS is_manual
            FROM note_relationships
            WHERE user_id = %s
              AND (
                  source_note_id = ANY(%s)
                  OR target_note_id = ANY(%s)
              )
              AND COALESCE(hop_count, 1) = 1
              AND (
                  score >= 0.30
                  OR COALESCE(is_pinned, false)
                  OR COALESCE(is_manual, false)
              )
        ),
        strongest_edge_per_neighbor AS (
            SELECT DISTINCT ON (neighbor_note_id)
                seed_note_id,
                neighbor_note_id AS note_id,
                score,
                relationship_type,
                explanation,
                is_pinned,
                is_manual
            FROM direct_edges
            ORDER BY neighbor_note_id, is_pinned DESC, is_manual DESC, score DESC
        )
        SELECT *
        FROM strongest_edge_per_neighbor
        ORDER BY
            (score
                + CASE WHEN is_pinned THEN 0.10 ELSE 0 END
                + CASE WHEN is_manual THEN 0.05 ELSE 0 END
            ) DESC
        LIMIT %s;
    """

    try:
        conn = get_db_conn()
        cur = conn.cursor()
        cur.execute(sql, [
            seed_note_ids,
            seed_note_ids,
            user_id,
            seed_note_ids,
            seed_note_ids,
            limit + len(seed_note_ids),
        ])
        rows = [dict(row) for row in cur.fetchall()]
        cur.close()
        conn.close()
    except Exception:
        logging.exception("graph neighbor retrieval failed")
        return []

    seed_ids = set(seed_note_ids)
    return [row for row in rows if int(row["note_id"]) not in seed_ids][:limit]


def fetch_graph_neighbor_chunks(
    embedding: list[float],
    user_id: int,
    neighbors: list[dict],
    seed_titles: dict[int, str],
) -> list[dict]:
    """
    Retrieve the question-relevant chunk for each selected graph neighbor.
    The graph makes a note eligible; vector similarity chooses its evidence.
    """
    if not neighbors:
        return []

    note_ids = [int(neighbor["note_id"]) for neighbor in neighbors]
    emb_literal = "ARRAY[" + ",".join(map(str, embedding)) + "]::vector"
    sql = f"""
        SELECT DISTINCT ON (note_id)
            note_id,
            chunk_index,
            chunk_text,
            metadata,
            embedding <-> {emb_literal} AS distance
        FROM note_vectors
        WHERE note_id = ANY(%s)
          AND (metadata->>'user_id')::int = %s
        ORDER BY note_id, distance;
    """

    try:
        conn = get_db_conn()
        cur = conn.cursor()
        cur.execute(sql, [note_ids, user_id])
        chunks_by_note_id = {int(row["note_id"]): dict(row) for row in cur.fetchall()}
        cur.close()
        conn.close()
    except Exception:
        logging.exception("graph evidence retrieval failed")
        return []

    graph_chunks = []
    for neighbor in neighbors:
        note_id = int(neighbor["note_id"])
        chunk = chunks_by_note_id.get(note_id)
        if not chunk:
            continue

        seed_note_id = int(neighbor["seed_note_id"])
        chunk["retrieval"] = "graph_related"
        chunk["graph_seed_note_id"] = seed_note_id
        chunk["graph_seed_title"] = seed_titles.get(seed_note_id, f"Note #{seed_note_id}")
        chunk["relationship_type"] = neighbor["relationship_type"]
        chunk["relationship_score"] = float(neighbor["score"])
        chunk["relationship_explanation"] = neighbor.get("explanation") or ""
        chunk["is_pinned"] = bool(neighbor["is_pinned"])
        chunk["is_manual"] = bool(neighbor["is_manual"])
        graph_chunks.append(chunk)

    return graph_chunks


@app.post("/ask", response_model=AskResponse)
def ask(req: AskRequest):
    """
    Full RAG pipeline:
      1. Embed the user's question.
      2. Retrieve diverse semantic evidence from several notes.
      3. Add a small amount of direct related-note graph evidence.
      4. Build a context + history-aware prompt and call the LLM.
      5. Return the answer + source chunks.
    """
    # --- 1. Embed question ---
    try:
        q_embeddings = embed_texts([req.question])
    except Exception as e:
        logging.exception("embedding question failed")
        raise HTTPException(500, f"Embedding failed: {e}")

    q_vec = q_embeddings[0]

    # --- 2. Retrieve semantic candidates (scoped to user if provided) ---
    emb_literal = "ARRAY[" + ",".join(map(str, q_vec)) + "]::vector"

    user_filter = ""
    note_limit = max(1, min(req.limit or 5, 5))
    candidate_limit = max(25, note_limit * 6)
    filter_params: list = [candidate_limit]
    if req.user_id is not None:
        user_filter = "WHERE (metadata->>'user_id')::int = %s"
        filter_params = [req.user_id, candidate_limit]

    sql = f"""
        SELECT note_id, chunk_index, chunk_text, metadata,
               embedding <-> {emb_literal} AS distance
        FROM note_vectors
        {user_filter}
        ORDER BY distance
        LIMIT %s;
    """
    try:
        conn = get_db_conn()
        cur  = conn.cursor()
        cur.execute(sql, filter_params)
        rows = [dict(r) for r in cur.fetchall()]
        cur.close()
        conn.close()
    except Exception as e:
        logging.exception("retrieve failed during /ask")
        raise HTTPException(500, f"Retrieval failed: {e}")

    semantic_chunks, seed_note_ids = select_diverse_note_chunks(rows, note_limit)
    seed_titles = {
        int(row["note_id"]): (row.get("metadata") or {}).get("title", f"Note #{row['note_id']}")
        for row in semantic_chunks
    }
    graph_neighbors = (
        fetch_direct_graph_neighbors(req.user_id, seed_note_ids)
        if req.user_id is not None
        else []
    )
    graph_chunks = (
        fetch_graph_neighbor_chunks(q_vec, req.user_id, graph_neighbors, seed_titles)
        if req.user_id is not None
        else []
    )
    evidence_rows = semantic_chunks + graph_chunks

    # --- 3. Build prompt ---
    # System context: aggregate stats if provided
    stats_lines = []
    if req.meta:
        note_count = req.meta.get("total_notes")
        if note_count is not None:
            stats_lines.append(f"- The user currently has {note_count} note(s) in total.")

    stats_context = (
        "\n### User Stats\n" + "\n".join(stats_lines) + "\n"
        if stats_lines else ""
    )

    # Retrieved note chunks as context
    if evidence_rows:
        context_parts = []
        for i, row in enumerate(evidence_rows, 1):
            meta  = row.get("metadata") or {}
            title = meta.get("title", f"Note #{row['note_id']}")
            section_title = meta.get("section_title")
            if section_title and section_title != title:
                title = f"{title} - {section_title}"
            retrieval_label = "Semantic match"
            if row.get("retrieval") == "graph_related":
                retrieval_label = (
                    f"Direct graph relation to {row['graph_seed_title']} "
                    f"({row['relationship_type']}; score {row['relationship_score']:.2f})"
                )
                if row.get("relationship_explanation"):
                    retrieval_label += f": {row['relationship_explanation']}"

            chunk_text = str(row["chunk_text"])[:1800]
            context_parts.append(f"[{i}] {title} - {retrieval_label}\n{chunk_text}")
        notes_context = "\n\n".join(context_parts)
    else:
        notes_context = "(No relevant notes found)"

    # Conversation history
    history_text = ""
    if req.history:
        history_lines = []
        for msg in req.history[-6:]:  # last 3 turns (6 messages)
            label = "User" if msg.role == "user" else "Assistant"
            history_lines.append(f"{label}: {msg.content}")
        history_text = "\n### Conversation History\n" + "\n".join(history_lines) + "\n"

    external_context = (
        f"\n### Additional Context\n{req.context.strip()}\n"
        if req.context and req.context.strip()
        else ""
    )

    prompt = (
        "You are a helpful assistant that answers questions based on the user's personal notes. "
        "IMPORTANT: The 'User Stats' section below contains aggregate facts directly from the database. "
        "Use them to answer general questions about the user's account (like total note counts). "
        "The 'Relevant Notes' section contains specific note content found by searching. "
        "If information is missing, say so. Do not hallucinate. "
        "Direct graph relationships are supporting context; prefer the chunks that directly answer the question.\n"
        f"{stats_context}"
        f"{history_text}"
        f"{external_context}"
        f"\n### Relevant Notes\n{notes_context}\n\n"
        f"### Current Question\nUser: {req.question}\nAssistant:"
    )

    # --- 4. Generate answer ---
    from models import GenerateRequest as GR
    gen_req = GR(
        prompt=prompt,
        max_tokens=req.max_tokens,
        temperature=req.temperature,
        model=req.model,
    )
    try:
        answer, model_used = generate_text(gen_req)
    except Exception as e:
        logging.exception("LLM generation failed during /ask")
        raise HTTPException(500, f"Generation failed: {e}")

    sources = [{k: v for k, v in r.items() if k != "distance"} for r in evidence_rows]

    return AskResponse(
        answer=answer,
        sources=sources,
        provider=MODEL_PROVIDER,
        model=model_used,
    )
