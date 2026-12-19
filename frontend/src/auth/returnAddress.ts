// Keycloak refuses a return address whose query uses one of its own words, such as ?code=, which NDI uses for the area.
// So the whole query travels packed in one parameter and is put back when the person returns.
const PACKED = 'return_query';

/** The address to give Keycloak for coming back to `address`. */
export function pack(address: string, base: string): string {
  const url = new URL(address, base);
  if (url.search && !url.searchParams.has(PACKED)) url.search = new URLSearchParams({ [PACKED]: url.search.slice(1) }).toString();
  return url.href;
}

/** The address the person left from, or null when `address` is not a packed one. Only the query can differ, never the site or path. */
export function unpack(address: string): string | null {
  const url = new URL(address);
  const query = url.searchParams.get(PACKED);
  if (query === null) return null;
  url.search = query;
  return url.href;
}
