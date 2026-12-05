"""Gemini through Vertex AI, with no API key.

The VM's own Google sign-in (Application Default Credentials from the metadata server) is used,
so nothing secret is stored anywhere. Needs, in Google Cloud:
  * the Vertex AI API turned on in the project,
  * the VM's service account given the "Vertex AI User" role,
  * the VM's access scope "cloud-platform" (Allow full access to all Cloud APIs).
"""
from __future__ import annotations

import os
import time

import httpx
from fastapi import HTTPException

META = os.getenv("GCE_METADATA_HOST", "metadata.google.internal")
LOCATION = os.getenv("VERTEX_LOCATION", "global")
DEFAULT_MODEL = os.getenv("VERTEX_MODEL", "gemini-4-neon")
_tok: dict = {"value": "", "until": 0.0}
_project: dict = {"id": os.getenv("GCP_PROJECT", "")}


async def _meta(http: httpx.AsyncClient, path: str) -> httpx.Response:
    try:
        return await http.get(f"http://{META}/computeMetadata/v1/{path}", headers={"Metadata-Flavor": "Google"}, timeout=5.0)
    except httpx.HTTPError as e:
        raise HTTPException(503, f"no Google sign-in on this server (metadata server unreachable: {e.__class__.__name__})")


async def _token(http: httpx.AsyncClient) -> str:
    if _tok["value"] and _tok["until"] > time.time() + 60:
        return _tok["value"]
    res = await _meta(http, "instance/service-accounts/default/token")
    if res.status_code != 200:
        raise HTTPException(503, f"no Google sign-in on this server (metadata said {res.status_code})")
    j = res.json()
    _tok["value"], _tok["until"] = j["access_token"], time.time() + int(j.get("expires_in", 300))
    return _tok["value"]


async def _project_id(http: httpx.AsyncClient) -> str:
    if not _project["id"]:
        res = await _meta(http, "project/project-id")
        if res.status_code != 200:
            raise HTTPException(503, "could not read the Google Cloud project id")
        _project["id"] = res.text.strip()
    return _project["id"]


async def generate(http: httpx.AsyncClient, data: dict) -> dict:
    """data: {"system": str, "user": str, "model"?: str}. Returns Vertex's generateContent reply as is."""
    system, user = str(data.get("system") or ""), str(data.get("user") or "")
    if not user or len(system) + len(user) > 200_000:
        raise HTTPException(400, "need a user prompt (and under 200k characters)")
    model = str(data.get("model") or DEFAULT_MODEL)
    if not model.replace("-", "").replace(".", "").replace("_", "").isalnum():
        raise HTTPException(400, "bad model name")
    host = "aiplatform.googleapis.com" if LOCATION == "global" else f"{LOCATION}-aiplatform.googleapis.com"
    url = f"https://{host}/v1/projects/{await _project_id(http)}/locations/{LOCATION}/publishers/google/models/{model}:generateContent"
    search = bool(data.get("search"))
    body = {
        "systemInstruction": {"parts": [{"text": system}]},
        "contents": [{"role": "user", "parts": [{"text": user}]}],
        "generationConfig": {
            "responseMimeType": "application/json",
            "temperature": 0,
            "maxOutputTokens": int(os.getenv("VERTEX_MAX_TOKENS", "32768")),  # room for thinking + the answer
            "thinkingConfig": {"thinkingLevel": os.getenv("VERTEX_THINKING", "LOW")},  # fast: stock lines need little thinking
        },
    }
    if search:
        body["tools"] = [{"googleSearch": {}}]  # let Gemini look things up on Google Search

    async def send(b: dict) -> httpx.Response:
        try:
            return await http.post(url, json=b, headers={"Authorization": f"Bearer {await _token(http)}"}, timeout=150.0)
        except httpx.HTTPError as e:
            raise HTTPException(504, f"Vertex AI did not answer: {e.__class__.__name__}")

    res = await send(body)
    if res.status_code == 400 and "thinking" in res.text.lower():
        body["generationConfig"].pop("thinkingConfig", None)  # a model without thinking levels
        res = await send(body)
    if res.status_code == 400 and search:
        # Some models refuse JSON mode together with Google Search: ask again without JSON mode (the prompt still asks for JSON).
        body["generationConfig"].pop("responseMimeType", None)
        res = await send(body)
    if res.status_code == 401:
        _tok["value"] = ""
    if res.status_code >= 400:
        raise HTTPException(res.status_code, "Vertex AI said: " + res.text[:400])
    return res.json()
