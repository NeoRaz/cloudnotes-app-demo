# ai/app/models.py
from typing import List, Union, Optional
from pydantic import BaseModel


class EmbedRequest(BaseModel):
    input: Optional[Union[str, List[str]]] = None
    prompt: Optional[Union[str, List[str]]] = None
    model: Optional[str] = None
    options: Optional[dict] = None
    batch_size: Optional[int] = 32


class EmbedResponse(BaseModel):
    embeddings: List[List[float]]
    model: str


class GenerateRequest(BaseModel):
    prompt: str
    max_tokens: Optional[int] = 1024
    temperature: Optional[float] = 0.2
    model: Optional[str] = None


class GenerateResponse(BaseModel):
    text: str
    provider: str
    model: str


class NoteEnrichmentRequest(BaseModel):
    title: str
    content: str
    suggest_title: bool = False
    max_summary_sentences: Optional[int] = 3
    max_topics: Optional[int] = 5
    max_keywords: Optional[int] = 12
    max_tags: Optional[int] = 6


class NoteEnrichmentResponse(BaseModel):
    summary: str
    topics: List[str]
    keywords: List[str]
    tags: List[str]
    suggested_title: str = ""
    quality_status: str = "needs_review"
    quality_notes: List[str] = []
    confidence: Optional[float] = None
    model: str

class SemanticPlanRequest(BaseModel):
    units: List[str]
    max_sections: Optional[int] = 8

class SemanticPlanResponse(BaseModel):
    sections: List[dict]
    model: str


class RetrieveRequest(BaseModel):
    embedding: List[float]
    limit: Optional[int] = 5
    user_id: Optional[int] = None



class HistoryMessage(BaseModel):
    role: str   # "user" or "assistant"
    content: str


class AskRequest(BaseModel):
    """
    High-level Graph RAG endpoint: embed the question, retrieve diverse note
    evidence, then add a small amount of direct graph context.
    """
    question: str
    # Maximum number of distinct semantic notes to ground the answer with.
    limit: Optional[int] = 5
    max_tokens: Optional[int] = 1024
    temperature: Optional[float] = 0.2
    model: Optional[str] = None
    # Optional: filter retrieved chunks to a specific user's notes
    user_id: Optional[int] = None
    # Optional: conversation history for multi-turn memory
    history: Optional[List[HistoryMessage]] = None
    # Optional: aggregate stats injected by Laravel (e.g. total note count)
    meta: Optional[dict] = None
    # Optional: externally provided context (e.g. from Graph RAG)
    context: Optional[str] = None


class AskResponse(BaseModel):
    answer: str
    sources: List[dict]
    provider: str
    model: str
