#!/usr/bin/env python3
"""Small OpenAI-compatible bridge for the OpenCode v2 CLI.

The Venom panel speaks the OpenAI chat-completions protocol. OpenCode is an
agent CLI, not a chat API, so this bridge turns one chat request into one
OpenCode "run" and returns the assistant text.

Safety:
  * only listens on 127.0.0.1;
  * runs as www-data in an empty workspace;
  * uses the "venom-chat" OpenCode agent, whose permissions deny every tool;
  * no prompt or response content is written to the logs.
"""

from __future__ import annotations

import json
import os
import re
import subprocess
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Any

PORT = int(os.environ.get("BRIDGE_PORT", "8791"))
BIN = os.environ.get("OPENCODE_BIN", "/opt/opencode/bin/opencode")
WORKDIR = os.environ.get("OPENCODE_WORKDIR", "/var/lib/venom-ai/work")
HOME = os.environ.get("OPENCODE_HOME", "/var/lib/venom-ai")
TIMEOUT = int(os.environ.get("OPENCODE_TIMEOUT", "110"))
MODEL = os.environ.get("OPENCODE_MODEL", "gemininative/gemini-3.8-flash")
FALLBACK_MODEL = os.environ.get("OPENCODE_FALLBACK_MODEL", "").strip()
MAX_CONCURRENCY = max(1, int(os.environ.get("OPENCODE_MAX_CONCURRENCY", "2")))
MAX_PROMPT_BYTES = 400_000
ENV_FILE = os.environ.get("OPENCODE_ENV_FILE", os.path.join(HOME, "bridge.env"))

# The friendly alias is backed by whatever provider the panel admin configured.
DEFAULT_FAST_MODEL = os.environ.get("OPENCODE_FAST_MODEL", "gemininative/gemini-3.8-flash")

MODELS = [
    "opencode/venom-fast",
    "gemininative/gemini-3.8-flash",
    "opencode/big-pickle",
    "opencode/deepseek-v4.1-flash-free",
    "opencode/flint-40b-free",
    "opencode/hy4-flash-free",
    "opencode/iceman-free",
    "opencode/mimo-v2.6-flash-free",
    "opencode/nemotron-3.5-lightning-free",
    "opencode/nemotron-3.5-super-vl-free",
    "opencode/seaglass-alpha-free",
    "opencode/tidepool-alpha-free",
]

SEMAPHORE = threading.BoundedSemaphore(MAX_CONCURRENCY)
ANSI = re.compile(r"\x1b\[[0-9;?]*[A-Za-z]")


def read_env_file(path: str = ENV_FILE) -> dict[str, str]:
    """Read KEY=VALUE pairs from the bridge env file on every request.

    This means an administrator can paste an API key in the panel and it takes
    effect immediately, without restarting the service.
    """
    values: dict[str, str] = {}
    try:
        with open(path, "r", encoding="utf-8") as handle:
            for line in handle:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                key, value = line.split("=", 1)
                values[key.strip()] = value.strip().strip('"').strip("'")
    except OSError:
        pass

    return values


def env_value(name: str, default: str = "") -> str:
    file_values = read_env_file()
    value = file_values.get(name) or os.environ.get(name) or default
    return value.strip()


def fast_model() -> str:
    return env_value("OPENCODE_FAST_MODEL", DEFAULT_FAST_MODEL) or DEFAULT_FAST_MODEL


def available_models() -> list[str]:
    models = list(MODELS)
    extra = env_value("OPENCODE_EXTRA_MODELS", "")
    for model in extra.split(","):
        model = model.strip()
        if model and model not in models:
            models.append(model)

    return models


def resolve_alias(model: str) -> str:
    return fast_model() if model == "opencode/venom-fast" else model

PREAMBLE = (
    "You are the text-only backend for the Venom panel AI assistant. "
    "Read the transcript below and write the next assistant reply. "
    "You cannot use tools; never attempt to. "
    "If the transcript contains a TOOL PROTOCOL section, follow it exactly: "
    "reply with only one JSON object for a tool call, or a final normal answer. "
    "Do not wrap the JSON in code fences. Do not add commentary before or after it."
)


def serialise(messages: list[dict[str, Any]]) -> str:
    """Turn an OpenAI message array into one readable transcript."""
    parts: list[str] = [PREAMBLE, ""]
    for message in messages:
        if not isinstance(message, dict):
            continue
        role = str(message.get("role", "user"))
        content = message.get("content")
        if isinstance(content, list):
            content = "\n".join(
                str(part.get("text", "")) for part in content if isinstance(part, dict)
            )
        if content is None:
            content = ""
        content = str(content)

        if role == "system":
            label = "SYSTEM INSTRUCTIONS"
        elif role == "assistant":
            label = "PREVIOUS ASSISTANT REPLY"
        elif role == "tool":
            name = str(message.get("name", "")).strip()
            label = "TOOL RESULT" + (f" ({name})" if name else "")
        else:
            label = "USER"

        parts.append(f"===== {label} =====")
        parts.append(content)
        parts.append("")

    parts.append("===== NEXT ASSISTANT REPLY =====")
    return "\n".join(parts)


def run_opencode(model: str, prompt: str) -> tuple[str, str | None]:
    """Run OpenCode once. Returns (text, error_message)."""
    if len(prompt.encode("utf-8")) > MAX_PROMPT_BYTES:
        return "", "The conversation is too large for the local OpenCode bridge."

    env = os.environ.copy()
    env.update(read_env_file())
    env["HOME"] = HOME
    env["XDG_CONFIG_HOME"] = os.path.join(HOME, ".config")
    env["XDG_DATA_HOME"] = os.path.join(HOME, ".local", "share")
    env["XDG_STATE_HOME"] = os.path.join(HOME, ".local", "state")
    env["XDG_CACHE_HOME"] = os.path.join(HOME, ".cache")
    env.setdefault("PATH", "/opt/opencode/bin:/usr/local/bin:/usr/bin:/bin")

    command = [
        BIN,
        "run",
        "--standalone",
        "--archived",
        "--agent",
        "venom-chat",
        "--model",
        model,
        "--format",
        "json",
        prompt,
    ]

    try:
        completed = subprocess.run(
            command,
            cwd=WORKDIR,
            env=env,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            timeout=TIMEOUT,
            check=False,
            text=True,
        )
    except subprocess.TimeoutExpired:
        return "", "OpenCode took too long to answer. Try a shorter request or switch models."
    except OSError as exc:
        return "", f"Could not start OpenCode: {exc}"

    texts: list[str] = []
    error_message: str | None = None

    for raw_line in completed.stdout.splitlines():
        line = raw_line.strip()
        if not line.startswith("{"):
            continue
        try:
            event = json.loads(line)
        except json.JSONDecodeError:
            continue

        if event.get("type") == "text":
            part = event.get("part") or {}
            text = part.get("text") if isinstance(part, dict) else None
            if isinstance(text, str) and text:
                texts.append(text)
        elif event.get("type") == "error":
            error = event.get("error") or {}
            if isinstance(error, dict):
                message = error.get("message") or error.get("type") or "OpenCode failed."
                error_message = str(message)
            else:
                error_message = str(error)

    text = "\n".join(texts).strip()
    if text:
        return ANSI.sub("", text), None

    if error_message:
        return "", ANSI.sub("", error_message)

    stderr = ANSI.sub("", completed.stderr or "").strip()
    if stderr:
        return "", stderr[-800:]

    return "", "OpenCode returned an empty response."


def is_free_limit(message: str) -> bool:
    lowered = message.lower()
    return "free usage limit" in lowered or "free-limit" in lowered or "free turn limit" in lowered


class Handler(BaseHTTPRequestHandler):
    server_version = "VenomOpenCodeBridge/1.0"

    def log_message(self, fmt: str, *args: Any) -> None:
        # Keep prompts and answers out of the service log.
        print(f"{self.address_string()} {fmt % args}", flush=True)

    def send_json(self, status: int, payload: dict[str, Any]) -> None:
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self) -> None:  # noqa: N802
        if self.path.rstrip("/") in ("/health", "/v1/health"):
            self.send_json(200, {"ok": True, "models": available_models()})
            return

        if self.path.rstrip("/") in ("/v1/models", "/models"):
            self.send_json(
                200,
                {
                    "object": "list",
                    "data": [
                        {"id": model, "object": "model", "created": 0, "owned_by": "opencode"}
                        for model in available_models()
                    ],
                },
            )
            return

        self.send_json(404, {"error": {"message": "Not found.", "type": "invalid_request_error"}})

    def do_POST(self) -> None:  # noqa: N802
        if self.path.rstrip("/") not in ("/v1/chat/completions", "/chat/completions"):
            self.send_json(404, {"error": {"message": "Not found.", "type": "invalid_request_error"}})
            return

        try:
            length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            length = 0
        if length <= 0 or length > MAX_PROMPT_BYTES * 2:
            self.send_json(413, {"error": {"message": "Request body is too large.", "type": "invalid_request_error"}})
            return

        try:
            payload = json.loads(self.rfile.read(length).decode("utf-8"))
        except (UnicodeDecodeError, json.JSONDecodeError):
            self.send_json(400, {"error": {"message": "Invalid JSON body.", "type": "invalid_request_error"}})
            return

        if not isinstance(payload, dict):
            self.send_json(400, {"error": {"message": "Invalid JSON body.", "type": "invalid_request_error"}})
            return

        # The panel retries without tools and uses its JSON tool protocol. That
        # keeps every action inside the panel's permission checks.
        if payload.get("tools"):
            self.send_json(
                400,
                {
                    "error": {
                        "message": "Native tools are not supported by the local OpenCode bridge; retry without tools.",
                        "type": "invalid_request_error",
                    }
                },
            )
            return

        messages = payload.get("messages")
        if not isinstance(messages, list) or not messages:
            self.send_json(400, {"error": {"message": "messages must be a non-empty array.", "type": "invalid_request_error"}})
            return

        requested = str(payload.get("model") or "").strip()
        model = requested if requested in available_models() else env_value("OPENCODE_MODEL", MODEL)
        run_model = resolve_alias(model)
        prompt = serialise(messages)

        acquired = SEMAPHORE.acquire(timeout=5)
        if not acquired:
            self.send_json(503, {"error": {"message": "The local AI is busy. Try again in a moment.", "type": "server_error"}})
            return

        try:
            text, error = run_opencode(run_model, prompt)
            fallback = env_value("OPENCODE_FALLBACK_MODEL", FALLBACK_MODEL)
            if error and fallback and fallback != run_model and is_free_limit(error):
                text, error = run_opencode(fallback, prompt)
                if not error:
                    run_model = fallback
        finally:
            SEMAPHORE.release()

        if error:
            self.send_json(502, {"error": {"message": error, "type": "server_error"}})
            return

        now = int(time.time())
        self.send_json(
            200,
            {
                "id": "chatcmpl-" + uuid.uuid4().hex,
                "object": "chat.completion",
                "created": now,
                "model": run_model,
                "choices": [
                    {
                        "index": 0,
                        "message": {"role": "assistant", "content": text},
                        "finish_reason": "stop",
                    }
                ],
                "usage": {"prompt_tokens": 0, "completion_tokens": 0, "total_tokens": 0},
            },
        )


def main() -> None:
    server = ThreadingHTTPServer(("127.0.0.1", PORT), Handler)
    print(f"Venom OpenCode bridge listening on 127.0.0.1:{PORT}", flush=True)
    server.serve_forever()


if __name__ == "__main__":
    main()
