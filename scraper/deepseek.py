"""DeepSeek chat client (JSON mode, thinking off) with cost tracking."""
import json
import os
import threading
import time
import urllib.error
import urllib.request

API_URL = "https://api.deepseek.com/chat/completions"
BALANCE_URL = "https://api.deepseek.com/user/balance"
DEFAULT_MODEL = "deepseek-flash"

# USD per 1M tokens, DeepSeek peak rates (same table as the Ceylonica extension).
# Check https://api-docs.deepseek.com/quick_start/pricing and update if they change.
PRICES = {
    "deepseek-flash": {"input": 0.30, "cached": 0.006, "output": 1.20},
    "deepseek-v4-pro": {"input": 1.32, "cached": 0.044, "output": 3.96},
}

SYSTEM = (
    "You extract data for the CEYSTEM database. Use ONLY the source excerpt you are given. "
    "Never add facts that the excerpt does not state. Unknown values must be null. "
    "Reply with one JSON object and nothing else."
)


class DeepSeekFatal(Exception):
    """Bad key, no balance or budget reached: the run must stop."""


def load_key(folder):
    key = os.environ.get("DEEPSEEK_API_KEY", "").strip()
    env = os.path.join(folder, ".env")
    if not key and os.path.exists(env):
        for line in open(env, encoding="utf-8"):
            if line.strip().startswith("DEEPSEEK_API_KEY="):
                key = line.split("=", 1)[1].strip().strip('"').strip("'")
    return key


def balance(key):
    req = urllib.request.Request(BALANCE_URL, headers={"Authorization": "Bearer " + key})
    try:
        with urllib.request.urlopen(req, timeout=20) as res:
            j = json.loads(res.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        if e.code in (401, 403):
            raise DeepSeekFatal("The DeepSeek API key was rejected.") from e
        raise
    info = next((b for b in j.get("balance_infos", []) if b.get("currency") == "USD"),
                (j.get("balance_infos") or [{}])[0])
    return float(info.get("total_balance") or 0), info.get("currency", "USD")


class DeepSeek:
    def __init__(self, key, model=DEFAULT_MODEL, budget_usd=2.0):
        self.key, self.model, self.budget = key, model, budget_usd
        self.calls = self.input = self.cached = self.output = 0
        self.cost = 0.0
        self._lock = threading.Lock()

    def _add_usage(self, u):
        p = PRICES.get(self.model, PRICES[DEFAULT_MODEL])
        cached = u.get("prompt_cache_hit_tokens", 0)
        fresh = u.get("prompt_tokens", 0) - cached
        out = u.get("completion_tokens", 0)
        with self._lock:
            self.calls += 1
            self.input += fresh
            self.cached += cached
            self.output += out
            self.cost += (fresh * p["input"] + cached * p["cached"] + out * p["output"]) / 1e6

    def chat_json(self, prompt, max_tokens=500):
        if self.cost >= self.budget:
            raise DeepSeekFatal(f"Budget of ${self.budget:.2f} reached (Stop_If_Cost_Unexpected).")
        body = json.dumps({
            "model": self.model,
            "messages": [{"role": "system", "content": SYSTEM}, {"role": "user", "content": prompt}],
            "temperature": 0.1,
            "max_tokens": max_tokens,
            "response_format": {"type": "json_object"},
            "thinking": {"type": "disabled"},  # copying facts needs no hidden reasoning: cheaper
        }).encode("utf-8")
        for attempt in range(4):
            req = urllib.request.Request(API_URL, data=body, method="POST", headers={
                "Content-Type": "application/json", "Authorization": "Bearer " + self.key})
            try:
                with urllib.request.urlopen(req, timeout=90) as res:
                    j = json.loads(res.read().decode("utf-8"))
            except urllib.error.HTTPError as e:
                if e.code in (401, 403):
                    raise DeepSeekFatal("The DeepSeek API key was rejected.") from e
                if e.code == 402:
                    raise DeepSeekFatal("DeepSeek: no balance left. Top up, then run again to resume.") from e
                if (e.code == 429 or e.code >= 500) and attempt < 3:
                    wait = e.headers.get("Retry-After")
                    time.sleep(int(wait) if wait and wait.isdigit() else (5, 15, 30)[attempt])
                    continue
                raise
            except (urllib.error.URLError, TimeoutError):
                if attempt < 3:
                    time.sleep(5)
                    continue
                raise
            self._add_usage(j.get("usage") or {})
            choice = (j.get("choices") or [{}])[0]
            text = (choice.get("message") or {}).get("content") or ""
            if choice.get("finish_reason") == "length" and attempt < 3 and max_tokens < 2000:
                max_tokens = min(max_tokens * 2, 2000)  # JSON was cut off: retry once with more room
                body = json.loads(body)
                body["max_tokens"] = max_tokens
                body = json.dumps(body).encode("utf-8")
                continue
            if not text.strip() and attempt < 3:
                continue  # JSON mode can return empty content: retry
            try:
                return json.loads(text)
            except json.JSONDecodeError:
                if attempt < 3:
                    continue
                return None
        return None
