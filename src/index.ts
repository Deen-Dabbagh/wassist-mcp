import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { createWassistMcp } from './server.js';
import { WordPressClient } from './wordpress.js';

async function main() {
  const client = new WordPressClient({
    url: process.env.WORDPRESS_URL ?? '',
    username: process.env.WORDPRESS_USERNAME ?? '',
    applicationPassword: process.env.WORDPRESS_APPLICATION_PASSWORD ?? '',
  });
  const server = createWassistMcp(client, process.env.WASSIST_READ_ONLY === '1');
  await server.connect(new StdioServerTransport());
}

main().catch(() => {
  // stdout is reserved for the MCP wire protocol. Never print configuration credentials.
  console.error('Wassist MCP could not start. Check the WordPress environment variables and runtime.');
  process.exitCode = 1;
});
