#!/usr/bin/env bash
# Smoke test the MCP endpoint with the demo tokens.
set -euo pipefail
BASE=${BASE:-http://127.0.0.1:8080}
TOK=${TOKEN_FILE:-/tmp/mcp_demo_tokens.json}
M=$(python3 -c "import json;print(json.load(open('$TOK'))['maria'])")
S=$(python3 -c "import json;print(json.load(open('$TOK'))['sam'])")
call(){ curl -s "$BASE/mcp" -H "Authorization: Bearer $1" -H "Content-Type: application/json" -H "Accept: application/json, text/event-stream" -d "$2"; }
show(){ python3 -c "
import json,sys
d=json.load(sys.stdin)
r=d.get('result',d)
if 'tools' in r: print([t['name'] for t in r['tools']])
elif 'structuredContent' in r: print(('ERROR ' if r.get('isError') else '')+json.dumps(r['structuredContent'])[:500])
elif 'content' in r: print(('ERROR ' if r.get('isError') else '')+r['content'][0]['text'][:500])
else: print(json.dumps(d)[:500])"; }
echo "1 initialize (maria)";   call $M '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' | show
echo "2 tools for sam (read only)"; call $S '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' | show
echo "3 tools for maria (editor)";  call $M '{"jsonrpc":"2.0","id":3,"method":"tools/list"}' | show
echo "4 maria searches for the hidden internal note"; call $M '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"search_content","arguments":{"query":"budget"}}}' | show
echo "5 sam searches grants"; call $S '{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"search_content","arguments":{"query":"grant"}}}' | show
echo "6 sam tries to write"; call $S '{"jsonrpc":"2.0","id":6,"method":"tools/call","params":{"name":"create_draft","arguments":{"type":"article","title":"x","body":"y"}}}' | show
echo "7 maria creates a draft"; call $M '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"create_draft","arguments":{"type":"article","title":"Newsletter: naloxone outreach","body":"Free naloxone kits are available at every community center."}}}' | tee /tmp/draft.json | show
echo "8 maria tries to edit dana's article"; call $M '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"update_node","arguments":{"nid":1,"title":"Hacked"}}}' | show
