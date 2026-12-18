# Wassist MCP

A self-hosted Model Context Protocol connector for reviewing and editing WordPress content through an AI client. It extracts the versioned editing workflow from Wassist, a conversational website-management product by Deen Dabbagh.

The TypeScript MCP server talks to a companion WordPress plugin over HTTPS. The plugin uses native WordPress REST authentication and capabilities, stages a before-and-after preview, and applies or reverses it only if the stored post still matches the expected snapshot. It works with ordinary posts and pages.

## Architecture

```mermaid
flowchart LR
    H[Human and MCP client] <-->|stdio| M[TypeScript MCP server]
    M <-->|HTTPS and Application Password| W[WordPress REST plugin]
    W --> P[(Posts and pages)]
    W --> C[(Versioned change records)]
```

The MCP process connects to one site chosen in its environment. Tools accept content IDs, not destination URLs or credentials. WordPress performs the authorization and conflict checks on every request. An InnoDB transaction commits the content and change state together, with row locks protecting edits that occur between preview and apply or undo.

## Requirements

- Node.js 22 or newer, npm, and PHP 8.1 or newer for tests.
- A WordPress 6.5+ single-site installation with HTTPS, pretty REST URLs, and MySQL or MariaDB using InnoDB.
- An MCP client that can launch a local stdio server and ask the user to approve write actions.

## Set up WordPress

1. Create the plugin ZIP from the repository root.

   ```sh
   cd wordpress
   zip -r ../wassist-mcp-wordpress.zip wassist-mcp
   cd ..
   ```

2. In WordPress, upload the ZIP under Plugins → Add New → Upload Plugin, then activate it. The plugin creates its change-record table and an hourly expiry cleanup job.
3. Create a dedicated WordPress user with the editor capabilities needed for your use case. In that user's profile, generate an Application Password named `Wassist MCP`. You can revoke this credential independently in WordPress.

The REST routes are registered under `/wp-json/wassist-mcp/v1/`. WordPress must receive the Authorization header from its web server.

## Run the MCP connector

```sh
npm ci
npm run build
cp .env.example .env
```

Edit the local `.env` with the canonical HTTPS URL, WordPress username and generated Application Password. The file is ignored by Git. Set `WASSIST_READ_ONLY=1` to expose only the two read tools.

Configure a stdio MCP client using the absolute paths on your own computer. For example:

```json
{
  "mcpServers": {
    "wassist": {
      "command": "node",
      "args": [
        "--env-file=/absolute/path/wassist-mcp/.env",
        "/absolute/path/wassist-mcp/dist/index.js"
      ]
    }
  }
}
```

Restart the MCP client after adding the configuration. Start with a disposable test page. The connector writes only MCP protocol messages to stdout.

## Try a reviewed edit

1. Call `list_content` to find the test page, then `get_content` to obtain its current version.
2. Call `preview_content_change` with the ID, version and desired title, content, or status. Show the normalized `before` and `after` values to the human.
3. After the human approves the exact preview, call `apply_content_change` with its change ID and `confirmed: true`.
4. Read the page again and verify the result. If another editor changed it while the preview was pending, WordPress returns a conflict and preserves the intervening edit.
5. With separate approval, `undo_content_change` restores the original values when the current values still match the applied preview. `discard_content_change` invalidates a preview before it is applied.

| Tool | Purpose |
| --- | --- |
| `list_content` | Search editable posts or pages by text. |
| `get_content` | Read text, status and SHA-256 version. |
| `preview_content_change` | Store normalized before/after values for review. |
| `apply_content_change` | Apply an approved preview with a version check. |
| `undo_content_change` | Restore the original values if subsequent edits do not conflict. |
| `discard_content_change` | Discard a pending preview. |

## Security and design boundaries

- The MCP client must enforce human tool approval. Tool descriptions, annotations and the `confirmed` parameter communicate intent to the host. A model can supply the parameter itself, so it is not independent proof of human approval.
- WordPress checks authentication, editing permissions, publication rights and change-record ownership by WordPress user ID. Revoke the Application Password to prevent that credential from authenticating future requests.
- Credentials are supplied locally through environment variables and transmitted only to the configured HTTPS endpoint. Redirects are rejected. The connector uses no remote model API of its own. Content returned from WordPress is untrusted input to the MCP client.
- Previews expire in 24 hours. Expired snapshots are removed during cleanup and new previews. Deactivation clears outstanding change records. The records contain the edited text, so restrict database access and configure backups appropriately.
- Transactions and row locks protect the declared title, content and status fields. Other WordPress plugins may perform external actions or nontransactional writes during update hooks. Test compatibility on staging before editing production content. WordPress multisite and custom post types are outside this example's supported setup.

## Development and tests

```sh
npm ci
npm test
```

The suite exercises SDK tool registration, schema validation, real stdio initialization, HTTP endpoint confinement, response handling and a PHP workflow with WordPress and database test doubles. It includes stale previews, conflicting undo, permissions, retries, expiry and rollback cases. PHP syntax checking is also part of CI. The real WordPress integration test runs against a fresh database in CI and covers native Application Password authentication, revocation, cross-user ownership, and stale-preview rejection.

## License

MIT. See [LICENSE](LICENSE).
