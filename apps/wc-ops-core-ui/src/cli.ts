/**
 * `wc-ops-ui --prefix lws --out apps/ui [--check] [--preview]` (core ADR-007 §2): writes the plugin's
 * tokens.css, theme.css and components.css, renamed to its prefix, and with `--preview` the preview page.
 * `--check` writes nothing and fails when a file is missing or stale.
 */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { assertPrefix } from './prefix';
import { buildCss } from './tokens/build';

export interface CliIo {
  log: (line: string) => void;
  error: (line: string) => void;
}

export const USAGE = 'Usage: wc-ops-ui --prefix <prefix> --out <dir> [--check] [--preview]';

/** Returns the exit code. */
export async function main(args: string[], io: CliIo = console, cwd = process.cwd()): Promise<number> {
  const value = (flag: string): string | undefined => {
    const index = args.indexOf(flag);
    return index >= 0 ? args[index + 1] : undefined;
  };
  const prefix = value('--prefix');
  const out = value('--out');
  if (!prefix || !out) {
    io.error(USAGE);
    return 2;
  }
  try {
    assertPrefix(prefix);
  } catch (error) {
    io.error((error as Error).message);
    return 2;
  }

  const files: Record<string, string> = { ...buildCss(prefix) };
  if (args.includes('--preview')) {
    const { renderPreview } = await import('./preview/page');
    Object.assign(files, renderPreview(prefix));
  }

  const dir = resolve(cwd, out);
  if (args.includes('--check')) {
    const stale = Object.entries(files).filter(
      ([file, content]) => !existsSync(resolve(dir, file)) || readFileSync(resolve(dir, file), 'utf8') !== content,
    );
    for (const [file] of stale) {
      io.error(`${out}/${file} is out of date; run: wc-ops-ui --prefix ${prefix} --out ${out}`);
    }
    return stale.length === 0 ? 0 : 1;
  }
  mkdirSync(dir, { recursive: true });
  for (const [file, content] of Object.entries(files)) {
    writeFileSync(resolve(dir, file), content);
    io.log(`wrote ${out}/${file}`);
  }
  return 0;
}
