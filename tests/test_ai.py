import asyncio, json, httpx, pytest
from dawa4u_svc import ai
seen = {}
def handler(req: httpx.Request):
    if req.url.host == "metadata.google.internal":
        assert req.headers["Metadata-Flavor"] == "Google"
        if req.url.path.endswith("/token"):
            return httpx.Response(200, json={"access_token": "tok123", "expires_in": 3599})
        return httpx.Response(200, text="proj-x")
    seen["url"] = str(req.url); seen["auth"] = req.headers["authorization"]; seen["body"] = json.loads(req.content)
    return httpx.Response(200, json={"candidates": [{"content": {"parts": [{"text": "{\"ok\":1}"}]}}]})
def test_generate():
    async def go():
        async with httpx.AsyncClient(transport=httpx.MockTransport(handler)) as h:
            r = await ai.generate(h, {"system": "s", "user": "u", "model": "gemini-3.6-flash"})
            assert r["candidates"][0]["content"]["parts"][0]["text"] == '{"ok":1}'
            with pytest.raises(Exception): await ai.generate(h, {"system": "s", "user": "u", "model": "../x"})
    asyncio.run(go())
    assert seen["url"] == "https://aiplatform.googleapis.com/v1/projects/proj-x/locations/global/publishers/google/models/gemini-3.6-flash:generateContent"
    assert seen["auth"] == "Bearer tok123" and seen["body"]["generationConfig"]["temperature"] == 0


def test_search_and_json_fallback():
    calls = []
    def h(req: httpx.Request):
        if req.url.host == "metadata.google.internal":
            return httpx.Response(200, json={"access_token": "t", "expires_in": 3599}) if req.url.path.endswith("/token") else httpx.Response(200, text="p")
        b = json.loads(req.content); calls.append(b)
        if "responseMimeType" in b["generationConfig"]:
            return httpx.Response(400, json={"error": {"message": "json mode with tools unsupported"}})
        return httpx.Response(200, json={"candidates": [{"content": {"parts": [{"text": "{}"}]}}]})
    async def go():
        ai._tok["value"] = ""
        async with httpx.AsyncClient(transport=httpx.MockTransport(h)) as c:
            await ai.generate(c, {"system": "s", "user": "u", "search": True})
    asyncio.run(go())
    assert len(calls) == 2 and calls[0]["tools"] == [{"googleSearch": {}}] and "responseMimeType" not in calls[1]["generationConfig"]
