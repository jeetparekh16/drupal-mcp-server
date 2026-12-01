# MCP Gateway for Drupal

**Let LLM-powered AI assistants work with your Drupal site, safely.**

MCP Gateway turns a Drupal 11 site into a [Model Context Protocol](https://modelcontextprotocol.io) (MCP) server. Any MCP-compatible AI assistant or LLM agent can search, read and draft content through a set of tools, and every tool call runs as a real Drupal user, so roles, node access and field access all apply exactly as they do in the browser.

```
You:     "Find our naloxone guidance and draft a one-paragraph summary for the newsletter."
LLM:     → search_content {"query": "naloxone"}
         → get_node {"nid": 6}
         → create_draft {"type": "article", "title": "Newsletter: naloxone outreach", ...}
         "Done. The draft is unpublished and ready for an editor: /node/8/edit"
```

[![CI](../../actions/workflows/ci.yml/badge.svg)](../../actions/workflows/ci.yml)
![Drupal 11](https://img.shields.io/badge/Drupal-11-0678BE?logo=drupal&logoColor=white)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)
![MCP](https://img.shields.io/badge/MCP-2025--11--25-black)

## Why it matters

Organizations want AI help with their content, but they cannot give a model an admin account. MCP Gateway is built around that constraint:

- **The AI is never more powerful than the person using it.** Each token belongs to one Drupal user. The gateway uses Drupal's own authentication and access systems, so it inherits every permission, node grant and field access rule.
- **AI drafts, humans publish.** `create_draft` always saves content unpublished. `update_node` saves a new revision with a log message and never changes publication status, so every AI edit can be reviewed and reverted.
- **Every change has a receipt, and every receipt can be undone.** Write tools return a structured receipt (who, which tool, revision before and after, fields changed). `undo_change` reverses it by restoring the previous revision as a new one, and refuses if anyone edited the content since, so later work is never lost. This is the "governed action, verification and recovery" layer the [Drupal AI Initiative](https://www.drupal.org/about/ai/initiatives) lists as missing for agents acting on Drupal.
- **Everything is audited.** Each call is logged with the user, tool, arguments, outcome and duration, viewable at *Reports → MCP audit log*.
- **Admins stay in control.** Tools can be switched off site-wide, and each tool has its own permission per role.

## How it works

```mermaid
flowchart LR
    C["LLM assistant / any MCP client"] -- "POST /mcp<br/>JSON-RPC 2.0<br/>Bearer mcp_…" --> A
    subgraph Drupal 11
        A["McpTokenAuth<br/>(authentication provider)"] --> R["McpController<br/>Streamable HTTP"]
        R --> S["McpServer<br/>initialize · tools/list · tools/call"]
        S --> V["ArgumentValidator<br/>(JSON Schema)"]
        S --> P["McpTool plugins"]
        P --> E["Entity API<br/>node + field access"]
        S --> L[("Audit log")]
    end
```

| Layer | What it does |
|---|---|
| `McpTokenAuth` | A Drupal **authentication provider** for bearer tokens: OAuth access tokens (`mcpat_…`, narrowed to their scopes) or personal tokens (`mcp_…`). Only SHA-256 hashes are stored. Blocked users are rejected immediately. |
| `OAuthServer` | A minimal **OAuth 2.1 authorization server** following the MCP authorization spec: discovery metadata, dynamic client registration, authorization code with mandatory PKCE, refresh token rotation, resource indicators. |
| `McpController` | MCP [Streamable HTTP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports) endpoint. Returns `401` with `WWW-Authenticate` when unauthenticated, `202` for notifications, and checks `Origin` to block DNS-rebinding attacks. |
| `McpServer` | Transport-independent JSON-RPC 2.0 handler. Negotiates protocol versions `2025-11-25`, `2025-06-18` and `2025-03-26`. Tool failures go back to the model as `isError` results it can recover from; internal exceptions are logged, never leaked. |
| `McpTool` plugins | Each tool is a plugin discovered by a PHP attribute, so any module can add tools. |

## Tools

| Tool | Type | What it does |
|---|---|---|
| `site_info` | read | Site name, Drupal version, content counts, and which user the assistant acts as. |
| `list_content_types` | read | Content types, and whether the user may create each. |
| `search_content` | read | Search titles and bodies; returns only content the user may view, with summaries. |
| `get_node` | read | One item in full: body as plain text plus every field the user may view. |
| `create_draft` | write | New content, **always unpublished**, owned by the user, with a revision log. |
| `update_node` | write | Edit title or body as a **new revision**; respects "edit own/any" permissions. |
| `undo_change` | write | Reverse a change by its receipt: revert an edit to the previous revision, or delete an untouched draft. Refuses if the content changed since. |
| `list_changes` | read | Receipts for one content item, newest first, including which were undone. |

Tools return both readable JSON text and MCP `structuredContent`, and carry `readOnlyHint` / `idempotentHint` annotations so clients can ask for confirmation before write operations.

## Install

```bash
# In your Drupal 11 project
git clone https://github.com/<you>/drupal-mcp-server web/modules/custom/mcp_gateway
drush en mcp_gateway
```

1. **Grant permissions** at *People → Permissions*: "Connect AI assistants via MCP" plus one permission per tool (for example, give editors `create_draft`, and reviewers only the read tools).
2. **Connect**: clients that support MCP sign in (OAuth) only need the URL; the user approves on a Drupal consent screen. For other clients, each user can create a personal token on the **MCP tokens** tab of their profile (`/user/{uid}/mcp-tokens`). It is shown once.
3. **Optional settings** at *Configuration → Web services → MCP Gateway*: enable or disable tools, cap search results, set audit retention, allow browser origins.

## Connect an AI assistant

**Clients that support MCP sign in (OAuth 2.1):** add `https://your-site.example/mcp` as a remote server. That's all: the client discovers the site, registers itself, and opens a Drupal consent screen like this one, where the user chooses what to allow.

> **Allow Research Assistant to use Demo Health Site?**
> Research Assistant wants to act as **maria** through the MCP endpoint. It will get at most your own permissions, and every action is recorded in the audit log.
> It asks to: *Search and read content you can see*
> **[Allow]** **[Deny]**

Users see and disconnect connected apps on their **MCP tokens** tab.

**Clients with a token field** (Streamable HTTP): add a server with

- URL: `https://your-site.example/mcp`
- Header: `Authorization: Bearer mcp_your_token`

**Clients that only run local servers** (the common `mcpServers` JSON config, using the `mcp-remote` bridge)

```json
{
  "mcpServers": {
    "drupal": {
      "command": "npx",
      "args": ["-y", "mcp-remote", "https://your-site.example/mcp",
               "--header", "Authorization: Bearer mcp_your_token"]
    }
  }
}
```

**Any client, in code**: see [`examples/sdk-client.mjs`](examples/sdk-client.mjs), which uses the official MCP TypeScript SDK.

```bash
cd examples && npm install
MCP_URL=https://your-site.example/mcp MCP_TOKEN=mcp_… npm run demo
```

**Raw HTTP**

```bash
curl -s https://your-site.example/mcp \
  -H "Authorization: Bearer mcp_your_token" -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"search_content","arguments":{"query":"grant"}}}'
```

## Try the demo site

`demo/` builds a complete Drupal 11 site with MCP Gateway installed and seeded: a fictional community health organization with published articles, an unpublished internal note, and three users who show the permission model.

| User | Role | What their AI assistant can do |
|---|---|---|
| `maria` / `maria-demo` | AI assisted editor | Search, read, draft (always unpublished), edit her own content as revisions, undo |
| `sam` / `sam-demo` | AI read only reviewer | Search and read; write tools are not even listed |
| `dana` | Human editor, no MCP access | Owns the published articles, so maria's assistant cannot overwrite them |

```bash
./demo/setup.sh ~/mcp-demo-site          # PHP 8.3+ and Composer, SQLite, no database server
cd ~/mcp-demo-site/web && php -S 127.0.0.1:8080 .ht.router.php
TOKEN_FILE=~/mcp-demo-site/db/tokens.json ./demo/smoke.sh   # eight checks over real HTTP
```

Or with Docker (the site rebuilds from the seed on every start, so a hosted copy resets itself):

```bash
docker build -f demo/Dockerfile -t mcp-gateway-demo .
docker run -p 8080:8080 -e ADMIN_PASS=change-me mcp-gateway-demo
```

The smoke test shows the point of the module in eight calls: sam sees five read tools and maria eight, a search for the internal note finds nothing, sam's write attempt is refused, maria's draft is saved unpublished with a receipt, and her attempt to edit dana's article is refused.

## OAuth 2.1 and per tool scopes

The site acts as the authorization server for its own MCP endpoint, as described in the [MCP authorization specification](https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization):

| Step | Endpoint | Standard |
|---|---|---|
| A 401 from `/mcp` points to the resource metadata | `WWW-Authenticate: Bearer resource_metadata="…"` | RFC 9728 |
| Resource metadata names the authorization server | `/.well-known/oauth-protected-resource/mcp` | RFC 9728 |
| Authorization server metadata | `/.well-known/oauth-authorization-server` | RFC 8414 |
| Client registers itself (public clients only) | `POST /oauth/register` | RFC 7591 |
| User logs in to Drupal and approves on a consent screen | `GET /oauth/authorize` | OAuth 2.1, PKCE S256 required |
| Code exchanged for tokens, bound to `/mcp` | `POST /oauth/token` | RFC 7636, RFC 8707 |

**Scopes:** `mcp:read` (all read-only tools, the default), `mcp:write` (all tools), or one tool at a time with `tool:<id>`, for example `tool:search_content`. A token can use a tool only if three things allow it: the admin enabled the tool, the user's role has the tool's permission, and the token's scope covers it. Scopes are enforced through Drupal's own permission check (a scoped account wrapper), so every tool listing and call applies them with no separate code path.

**Hardening:** codes are single use and expire in 10 minutes; a failed PKCE check burns the code; refresh tokens rotate, and reusing an old one revokes every token from that sign in; redirect URIs must be HTTPS or loopback, and requests with an unknown client or unregistered redirect show an error page instead of redirecting, so the endpoint cannot be used as an open redirector; registration is rate limited per IP address.

**Verified with the official MCP SDK's OAuth client:** it discovers the server, registers, completes sign in with PKCE through the consent screen, and calls tools within its granted scope, while a tool outside the scope is refused.

## Add your own tool

Drop a class into any module's `src/Plugin/McpTool/` directory. It appears in `tools/list`, gets its own permission, and is validated and audited automatically.

```php
namespace Drupal\my_module\Plugin\McpTool;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_gateway\Attribute\McpTool;
use Drupal\mcp_gateway\McpToolBase;

#[McpTool(
  id: 'count_open_requests',
  label: new TranslatableMarkup('Count open requests'),
  description: 'Number of open technical assistance requests, optionally for one state.',
)]
final class CountOpenRequests extends McpToolBase {

  public function getInputSchema(): array {
    return [
      'type' => 'object',
      'properties' => ['state' => ['type' => 'string', 'description' => 'Two-letter code']],
      'additionalProperties' => FALSE,
    ];
  }

  public function execute(array $arguments, AccountInterface $account): array {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'ta_request')
      ->condition('field_status', 'open');
    if (!empty($arguments['state'])) {
      $query->condition('field_state', $arguments['state']);
    }
    return ['open_requests' => (int) $query->count()->execute()];
  }

}
```

## Quality

- **44 PHPUnit tests, 650 assertions**: unit (schema validation), kernel (every tool, permission matrix, hidden content leaks, receipts and undo safety rules, OAuth codes, PKCE, refresh rotation and reuse detection, scope enforcement, audit log, tokens) and functional (the full OAuth flow over HTTP, consent and deny, open redirect protection, token UI, admin pages).
- **Verified with the official MCP SDK** (`@modelcontextprotocol/sdk`) against a live Drupal 11 site, including its OAuth client.
- **Drupal and DrupalPractice coding standards**: zero errors (`phpcs --standard=phpcs.xml.dist`).
- **GitHub Actions CI** on stable Drupal 11 and the 11.x development branch.
- Built on current Drupal 11 APIs: PHP attribute plugin discovery, object-oriented `#[Hook]` implementations, autowired services and constructor property promotion.

Run the tests locally from your Drupal project root:

```bash
export SIMPLETEST_DB=sqlite://localhost//tmp/test.sqlite SIMPLETEST_BASE_URL=http://127.0.0.1:8080
php -S 127.0.0.1:8080 -t web web/.ht.router.php &
vendor/bin/phpunit -c web/core --testdox web/modules/custom/mcp_gateway/tests
```

## Security notes

- Tokens are bearer credentials: use HTTPS, prefer OAuth (short lived access tokens, scoped) or expiring personal tokens, and revoke them from the profile tab. Deleting a user revokes all their tokens.
- Hidden and nonexistent content return the same message, so the gateway never confirms that content a user cannot see exists.
- Long argument values are truncated in the audit log so it does not become a second copy of your content.
- Unknown arguments are rejected (`additionalProperties: false`), and all queries go through the Entity API with access checks.

## Roadmap

- MCP **resources** for content types and taxonomies
- Media and taxonomy tools
- Client ID metadata documents (the newer MCP alternative to dynamic registration)
- Content moderation integration (submit drafts into an editorial workflow state)

## License

GPL-2.0-or-later, the same as Drupal.

Built by [Jeet Parekh](https://www.linkedin.com/in/jeetparekh16).
