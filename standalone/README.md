# Standalone Mautic REST MCP

This service runs independently of the PHP plugin. It exposes 12 read-only tools over Streamable HTTP. Search contacts and companies, list segments, emails, campaigns and forms, or get one of those records by ID. Results contain selected fields, never raw HTML or full profiles. Use `nextOffset` until null. No sends, mutations, stored credentials or server sessions.

Use Node 24 or newer. Run `npm ci --ignore-scripts`, `npm test`, then set `MAUTIC_ORIGIN` to the HTTPS origin of a Mautic instance with the REST API enabled and run `npm start`. Use a private network. For Docker, build this directory, name the service `iit-mcp-mautic`, and expose no host ports. The server listens on port 3000. GET /health checks the process only.

For Cortex, configure a remote connection at `http://iit-mcp-mautic:3000/mcp` and allow that hostname in the corresponding Cortex environment. Use a separate required secret header in each environment named `X-Mautic-Authorization`. Its value is the complete Mautic REST authorization value, e.g. `Bearer <access-token>` or `Basic <base64(username:password)>` if enabled. Use a dedicated read-only account. Replace expired tokens in the credential editor. No token refresh is performed.

Discovery works without credentials. Tool calls without a valid header format stop before any outbound call. Only the configured origin receives the credential as Authorization. Redirects are refused. The transport Authorization header is ignored. Do not expose the service publicly or supply credentials in chat.
