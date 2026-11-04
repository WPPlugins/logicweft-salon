#!/usr/bin/env node
// Runs the TypeScript CLI (src/cli.ts) through tsx, so plugins need no compile step (core ADR-007 §7).
import { fileURLToPath } from 'node:url';
import { register } from 'tsx/esm/api';

register({ tsconfig: fileURLToPath(new URL('../tsconfig.json', import.meta.url)) });
const { main } = await import('../src/cli.ts');
process.exitCode = await main(process.argv.slice(2));
