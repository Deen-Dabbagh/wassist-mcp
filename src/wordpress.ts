export type ContentType = 'post' | 'page';
export type ContentStatus = 'draft' | 'pending' | 'publish' | 'private';
export type ContentChanges = Partial<{ title: string; content: string; status: ContentStatus }>;
export type ChangeAction = 'apply' | 'undo' | 'discard';

export interface WordPressConfig {
  url: string;
  username: string;
  applicationPassword: string;
}

export interface ContentList {
  type: ContentType;
  search?: string;
  limit?: number;
  offset?: number;
}

const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

export class WordPressClient {
  private readonly endpoint: URL;
  private readonly authorization: string;

  constructor(config: WordPressConfig, private readonly transport: typeof fetch = fetch) {
    let url: URL;
    try {
      url = new URL(config.url);
    } catch {
      throw new Error('WORDPRESS_URL must be a valid HTTPS site URL.');
    }
    if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) {
      throw new Error('WORDPRESS_URL must be an HTTPS site URL without credentials, a query, or a fragment.');
    }
    if (!config.username || /[:\r\n]/.test(config.username) || !config.applicationPassword.trim()) {
      throw new Error('Set WORDPRESS_USERNAME and WORDPRESS_APPLICATION_PASSWORD.');
    }
    url.pathname = `${url.pathname.replace(/\/+$/, '')}/wp-json/wassist-mcp/v1/`;
    this.endpoint = url;
    const password = config.applicationPassword.replace(/\s/g, '');
    this.authorization = `Basic ${Buffer.from(`${config.username}:${password}`).toString('base64')}`;
  }

  listContent(params: ContentList) {
    const query = new URLSearchParams({ type: params.type });
    if (params.search !== undefined) query.set('search', params.search);
    if (params.limit !== undefined) query.set('limit', String(params.limit));
    if (params.offset !== undefined) query.set('offset', String(params.offset));
    return this.request(`content?${query}`);
  }

  getContent(id: number) {
    return this.request(`content/${id}`);
  }

  previewContent(id: number, version: string, changes: ContentChanges) {
    return this.request(`content/${id}/preview`, { version, changes });
  }

  changeAction(id: string, action: ChangeAction) {
    return this.request(`changes/${id}/${action}`, {});
  }

  private async request(path: string, body?: object): Promise<Record<string, unknown>> {
    const target = new URL(path, this.endpoint);
    if (target.origin !== this.endpoint.origin || !target.pathname.startsWith(this.endpoint.pathname)) {
      throw new Error('WordPress request escaped the configured connector endpoint.');
    }
    let response: Response;
    try {
      response = await this.transport(target, {
        method: body === undefined ? 'GET' : 'POST',
        headers: {
          Authorization: this.authorization,
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'Cache-Control': 'no-store',
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        redirect: 'error',
        signal: AbortSignal.timeout(15_000),
      });
    } catch {
      throw new Error('WordPress request failed. Check the canonical HTTPS URL and connection.');
    }
    const reader = response.body?.getReader();
    if (!reader) throw new Error('WordPress returned an empty response.');
    const chunks: Uint8Array[] = [];
    let size = 0;
    try {
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        size += value.byteLength;
        if (size > MAX_RESPONSE_BYTES) {
          await reader.cancel();
          throw new Error('WordPress response exceeded the size limit.');
        }
        chunks.push(value);
      }
    } finally {
      reader.releaseLock();
    }
    let data: unknown;
    try {
      data = JSON.parse(Buffer.concat(chunks).toString('utf8'));
    } catch {
      throw new Error(`WordPress returned invalid JSON (HTTP ${response.status}).`);
    }
    if (!data || typeof data !== 'object' || Array.isArray(data)) {
      throw new Error('WordPress returned an unexpected response.');
    }
    const object = data as Record<string, unknown>;
    if (!response.ok) {
      // Error messages can contain upstream diagnostics. Return only a constrained error code.
      const code = typeof object.code === 'string' && /^wassist_mcp_[a-z_]{1,48}$/.test(object.code)
        ? object.code : 'wordpress_error';
      throw new Error(`WordPress rejected the request (HTTP ${response.status}, ${code}).`);
    }
    return object;
  }
}
