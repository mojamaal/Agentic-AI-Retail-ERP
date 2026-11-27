TencentDB Agent Memory gateway (long-term memory for the Calimax AI copilot)
=============================================================================

Package : @tencentdb-agent-memory/memory-tencentdb 1.0.3 (MIT, Tencent)
Source  : https://github.com/TencentCloud/TencentDB-Agent-Memory
Needs   : Node.js 22.16 or newer

Start
  1. npm install --omit=dev          (first time only)
  2. npm start                       (or double-click start-memory.bat)
  It listens on 127.0.0.1:8420 only. Keep the window open while using the ERP.

Configuration is read from ..\.env
  TDAI_MEMORY_URL        http://127.0.0.1:8420   (blank = built-in memory only)
  TDAI_GATEWAY_API_KEY   optional shared secret between the ERP and the gateway
  GEMINI_API_KEY         used to distil conversations into memories (OpenAI-compatible endpoint)

Notes
  * Without a Gemini key the gateway stores and searches conversations but cannot distil them;
    the ERP's built-in memory covers recall in the meantime.
  * Conversation data is stored in memory-gateway\data\ . "Forget what it remembers about me"
    starts a new memory space for that user, so old memories are never recalled again; delete the
    data folder (with the gateway stopped) to erase them from disk.
  * With a key set, conversation text is sent to Google's Gemini API for distillation.
