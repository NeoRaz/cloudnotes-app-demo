# ai/app/utils.py
import os
import re
import json
import math
import logging
import requests
import psycopg2
from psycopg2.extras import RealDictCursor

# ---------------------------------------------------------------------------
# Simple Configuration
# ---------------------------------------------------------------------------
MODEL_PROVIDER      = os.environ.get("AI_MODEL_PROVIDER", "ollama")
OLLAMA_HOST         = os.environ.get("AI_ENDPOINT_URL", "http://host.minikube.internal:11434").replace("/v1", "")
LLM_MODEL       = os.environ.get("AI_LLM_MODEL", "llama3.2:latest")
EMBED_MODEL     = os.environ.get("AI_EMBEDDING_MODEL", "nomic-embed-text")

# ---------------------------------------------------------------------------
# 1. The Brain: LLM (Text Generation)
# ---------------------------------------------------------------------------
def call_ollama_llm(req, *, json_mode: bool = False) -> tuple[str, str]:
    """
    Forwards prompt to Ollama and cleans the response.
    """
    # Extract the actual prompt
    messages = getattr(req, "messages", [])
    prompt = messages[-1]["content"] if messages else getattr(req, "prompt", "")
    
    # The Call
    url = f"{OLLAMA_HOST}/api/generate"
    payload = {
        "model": getattr(req, "model", None) or LLM_MODEL,
        "prompt": prompt,
        "stream": False,
        "options": {
            "temperature": getattr(req, "temperature", 0.0),
            "num_predict": getattr(req, "max_tokens", 4096)
        }
    }
    if json_mode:
        # Enforce valid JSON at the model API, not only through the prompt.
        payload["format"] = "json"
    
    logging.info("Sending Ollama request", extra={"model": payload["model"], "json_mode": json_mode})
    resp = requests.post(url, json=payload, timeout=300)
    resp.raise_for_status()
    content = resp.json().get("response", "")

    # Strip thought blocks
    clean = re.sub(r'<think>.*?</think>', '', content, flags=re.DOTALL).strip()
    return clean, LLM_MODEL

# ---------------------------------------------------------------------------
# 2. The Sense: Embeddings (Vector Math)
# ---------------------------------------------------------------------------
def call_ollama_embedding(inputs: list[str]) -> list[list[float]]:
    """
    Processes embeddings one-by-one to prevent Ollama from crashing.
    """
    embeddings = []
    url = f"{OLLAMA_HOST}/api/embed"
    
    for text in inputs:
        payload = {"model": EMBED_MODEL, "input": str(text)[:20000]}
        resp = requests.post(url, json=payload, timeout=60)
        resp.raise_for_status()
        
        body = resp.json()
        embeddings.append(body.get("embedding") or body.get("embeddings", [[]])[0])

    return embeddings

# ---------------------------------------------------------------------------
# 3. Helpers (OpenAI Compatibility & DB)
# ---------------------------------------------------------------------------
def call_openai_embedding(inputs): return call_ollama_embedding(inputs)
def call_openai_llm(req): return call_ollama_llm(req)

def get_db_conn():
    return psycopg2.connect(
        host=os.environ.get("PG_HOST", "postgres"),
        port=int(os.environ.get("PG_PORT", 5432)),
        dbname=os.environ.get("PG_DATABASE", "cloudnotes_vector"),
        user=os.environ.get("PG_USERNAME", "cloudnotes"),
        password=os.environ.get("PG_PASSWORD", "cloudnotes_pass"),
        cursor_factory=RealDictCursor,
    )


def extract_json_object(text: str) -> dict:
    """
    Extract the first JSON object from a model response.
    """
    if not text:
        raise ValueError("Empty model response")

    cleaned = text.strip()
    if cleaned.startswith("```"):
        cleaned = re.sub(r"^```(?:json)?\s*", "", cleaned, flags=re.IGNORECASE)
        cleaned = re.sub(r"\s*```$", "", cleaned)

    try:
        return json.loads(cleaned)
    except json.JSONDecodeError:
        start = cleaned.find("{")
        end = cleaned.rfind("}")
        if start == -1 or end == -1 or end <= start:
            raise
        return json.loads(cleaned[start : end + 1])


def normalize_string_list(value) -> list[str]:
    if value is None:
        return []
    if isinstance(value, str):
        items = [part.strip() for part in value.split(",")]
        return [item for item in items if item]
    if isinstance(value, list):
        out = []
        for item in value:
            if isinstance(item, str):
                cleaned = item.strip()
                if cleaned:
                    out.append(cleaned)
        return out
    return []


def fallback_note_enrichment(content: str, model: str) -> dict:
    """Return a usable summary when the LLM output cannot be parsed."""
    normalized = re.sub(r"\s+", " ", content).strip()
    sentences = re.split(r"(?<=[.!?])\s+", normalized)
    summary = " ".join(sentence for sentence in sentences if sentence)[:700].strip()
    return {
        "summary": summary,
        "topics": [],
        "keywords": [],
        "tags": [],
        "suggested_title": "",
        "quality_status": "needs_review",
        "quality_notes": ["AI metadata could not be generated automatically."],
        "confidence": None,
        "model": f"{model} (fallback)",
    }

def plan_semantic_sections(units: list[str], max_sections: int = 8) -> tuple[list[dict], str]:
    total_words = sum(len(re.findall(r"[\w]+", unit, re.UNICODE)) for unit in units)
    target_sections = max(1, min(max_sections, math.ceil(total_words / 700)))
    source_units = "\n\n".join(f"[{index}] {unit[:3200]}" for index, unit in enumerate(units))
    prompt = f"""Return one valid JSON object only: {{"sections":[{{"start":0,"end":2,"title":"source-grounded title"}}]}}.
Sections must be contiguous, ordered, and cover every zero-based source-unit index exactly once.
Keep each section below roughly 900 words. When there is no clear topic change, split at a natural source-unit boundary instead of creating an oversized section.
Aim for about {target_sections} meaningful note sections, using at most {max_sections}.
Group only coherent concepts. Do not omit, reorder, duplicate, or rewrite source text.
Numbered lines can be major chapters, nested subsections, steps, or list items. Do not make a standalone section merely because a line is numbered; keep procedural steps with the broader concept they support.
Each title must be a concise 2-10 word concept that describes the whole section, not a copied low-level heading, a list item, or a generic label such as "Overview". Use only concepts supported by the source text.

Source units:
{source_units}"""

    model_used = LLM_MODEL
    for attempt in range(2):
        retry_instruction = ""
        if attempt:
            retry_instruction = (
                f"\nYour previous plan was invalid. Return sections that cover every index from 0 "
                f"through {len(units) - 1} exactly once, with no gaps or overlaps."
            )
        req = type("SemanticPlanReq", (), {
            "prompt": prompt + retry_instruction,
            "model": None,
            "temperature": 0.0,
            "max_tokens": 1024,
        })()
        try:
            raw, model_used = call_ollama_llm(req, json_mode=True)
            parsed = extract_json_object(raw)
            sections = parsed.get("sections", []) if isinstance(parsed, dict) else []
            if semantic_plan_covers_units(sections, len(units)):
                return sections, model_used
        except (ValueError, json.JSONDecodeError, requests.RequestException) as error:
            logging.warning("Semantic planner response could not be parsed", extra={"attempt": attempt + 1, "error": str(error)})

        logging.warning("Semantic planner returned an incomplete plan", extra={"attempt": attempt + 1, "unit_count": len(units)})

    return [], model_used


def semantic_plan_covers_units(sections, unit_count: int) -> bool:
    if not isinstance(sections, list) or not sections or unit_count < 1:
        return False

    expected = 0
    for section in sections:
        if not isinstance(section, dict):
            return False
        start = section.get("start")
        end = section.get("end")
        if isinstance(start, bool) or isinstance(end, bool) or not isinstance(start, int) or not isinstance(end, int):
            return False
        if start != expected or end < start or end >= unit_count:
            return False
        expected = end + 1

    return expected == unit_count


def call_ollama_note_enrichment(title: str, content: str, *,
                                max_summary_sentences: int = 3,
                                max_topics: int = 5,
                                max_keywords: int = 12,
                                max_tags: int = 6,
                                suggest_title: bool = False) -> dict:
    """
    Produce structured note metadata from the note content.
    """
    prompt = f"""
You are a note analysis engine.

Return a single valid JSON object only. No markdown, no explanation.

Schema:
{{
  "summary": "2-4 concise sentences",
  "topics": ["broad topic 1", "broad topic 2"],
  "keywords": ["specific keyword 1", "specific keyword 2"],
  "tags": ["short user-facing tag 1", "short user-facing tag 2"],
  "suggested_title": "concise source-grounded title or empty string",
  "quality_status": "ready | needs_review | poor",
  "quality_notes": ["brief reason if review is needed"],
  "confidence": 0.0
}}

Rules:
- Summary should be neutral and informative.
- Topics should be broad conceptual areas.
- Keywords should be precise searchable terms.
- Tags should be short, user-facing labels.
- Deduplicate items and keep them relevant to the note.
- Use lowercase only for keywords and tags where appropriate.
- Limit summary to at most {max_summary_sentences} sentence(s).
- Return at most {max_topics} topics, {max_keywords} keywords, and {max_tags} tags.
- suggested_title must be 2-12 words and use only concepts supported by the source text.
- If title suggestion is not requested, return an empty suggested_title.
- quality_status is ready only when the text is a coherent, self-contained note section.
- Use needs_review for weak boundaries, partial thoughts, or unclear context; use poor for unusable text.
- confidence is a number from 0 to 1 for the quality assessment.

Title suggestion requested: {suggest_title}

Title:
{title}

Content:
{content[:20000]}
""".strip()

    req = type("EnrichmentReq", (), {
        "prompt": prompt,
        "model": None,
        "temperature": 0.0,
        "max_tokens": 1024,
    })()
    model_used = LLM_MODEL
    parsed = None
    for attempt in range(2):
        try:
            raw_text, model_used = call_ollama_llm(req, json_mode=True)
            parsed = extract_json_object(raw_text)
            break
        except (ValueError, json.JSONDecodeError, requests.RequestException) as error:
            logging.warning(
                "Ollama returned malformed note enrichment JSON; retrying",
                extra={"attempt": attempt + 1, "error": str(error)},
            )

    if parsed is None:
        logging.error("Using fallback note enrichment after malformed LLM JSON")
        return fallback_note_enrichment(content, model_used)

    return {
        "summary": str(parsed.get("summary", "")).strip(),
        "topics": normalize_string_list(parsed.get("topics")),
        "keywords": normalize_string_list(parsed.get("keywords")),
        "tags": normalize_string_list(parsed.get("tags")),
        "suggested_title": str(parsed.get("suggested_title", "")).strip(),
        "quality_status": str(parsed.get("quality_status", "needs_review")).strip(),
        "quality_notes": normalize_string_list(parsed.get("quality_notes")),
        "confidence": parsed.get("confidence"),
        "model": model_used,
    }
