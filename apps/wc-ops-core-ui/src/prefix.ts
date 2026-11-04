/**
 * The class and custom-property prefix (core ADR-007). The core's CSS and token source use `wco`; each plugin
 * gets its own (`TOKEN_PREFIXES`), so two plugins on one page never share a class, property or portal root.
 */
export const SOURCE_PREFIX = 'wco';

/** Lower-case letters and digits, starting with a letter; no dash, so `<prefix>-` is unambiguous. */
export function assertPrefix(prefix: string): string {
  if (!/^[a-z][a-z0-9]{1,15}$/.test(prefix)) throw new Error(`Invalid UI prefix "${prefix}".`);
  return prefix;
}

/** Renames every whole-word `wco` (`--wco-brand`, `.wco-btn`, `wco-font-wco`, `@container wco`) to `prefix`. */
export function renamePrefix(text: string, prefix: string): string {
  return text.replace(/\bwco\b/g, assertPrefix(prefix));
}
