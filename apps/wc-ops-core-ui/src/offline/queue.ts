/**
 * Actions made offline (core ADR-001 §6, from Plattivo ADR-049 §5 and ADR-051 §6): queued with their op id,
 * replayed in order on reconnect through the same requests; the server ignores a repeated op. A replay the
 * server refuses (403, 404, 409, 422) is dropped and reported; a network failure stops the replay until the
 * next reconnect.
 */
import type { Table } from 'dexie';

export interface QueuedRequest {
  /** REST path after the root, e.g. `plattivo/v1/tickets/5/ready`. */
  path: string;
  method: 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: Record<string, unknown>;
}

export interface QueuedOp {
  opId: string;
  request: QueuedRequest;
  queuedAt: number;
}

export interface QueueStore {
  add(op: QueuedOp): Promise<void>;
  /** Oldest first. */
  all(): Promise<QueuedOp[]>;
  remove(opId: string): Promise<void>;
  /** Log out: nothing queued may replay under the next user. */
  clear(): Promise<void>;
}

/** In memory (tests, and browsers without IndexedDB). */
export function memoryQueue(): QueueStore {
  const ops = new Map<string, QueuedOp>();
  return {
    add: async (op) => void ops.set(op.opId, op),
    all: async () => [...ops.values()].sort((a, b) => a.queuedAt - b.queuedAt),
    remove: async (opId) => void ops.delete(opId),
    clear: async () => ops.clear(),
  };
}

/**
 * Over a Dexie table the plugin owns (primary key `opId`, index `queuedAt`). The plugin keeps its database,
 * its other tables and its version upgrades; the core never opens a database itself, because a second Dexie
 * schema for the same database could drop the plugin's tables. Null (no IndexedDB) falls back to memory.
 */
export function tableQueue(table: Table<QueuedOp, string> | null): QueueStore {
  if (!table) return memoryQueue();
  return {
    add: async (op) => void (await table.put(op)),
    all: () => table.orderBy('queuedAt').toArray(),
    remove: (opId) => table.delete(opId),
    clear: () => table.clear(),
  };
}

export type Send = (op: QueuedOp) => Promise<unknown>;

export interface ReplayResult {
  sent: number;
  dropped: QueuedOp[];
  /** Ops still waiting (the network failed again). */
  left: number;
}

/** Statuses that mean the server read the op and will never take it. */
export const REFUSED: readonly number[] = [403, 404, 409, 422];

/** An HTTP status on an error: the server answered (any client's ApiError carries one). */
export function statusOf(error: unknown): number | null {
  if (typeof error !== 'object' || error === null || !('status' in error)) return null;
  const { status } = error as { status: unknown };
  return typeof status === 'number' ? status : null;
}

export function refused(error: unknown): boolean {
  const status = statusOf(error);
  return status !== null && REFUSED.includes(status);
}

export async function replay(store: QueueStore, send: Send): Promise<ReplayResult> {
  const ops = await store.all();
  const result: ReplayResult = { sent: 0, dropped: [], left: 0 };
  for (const [index, op] of ops.entries()) {
    try {
      await send(op);
      result.sent++;
    } catch (error) {
      if (!refused(error)) {
        result.left = ops.length - index;
        return result;
      }
      result.dropped.push(op);
    }
    await store.remove(op.opId);
  }
  return result;
}

export interface RunnerOptions {
  store: QueueStore;
  send: Send;
  online: () => boolean;
  /** Requests that must reach the server now and are never queued (e.g. a void). */
  sendOnly?: (request: QueuedRequest) => boolean;
  newId?: () => string;
  now?: () => number;
}

/**
 * Runs a request now, or queues it when offline or when the request cannot reach the server. An answer from
 * the server (an error with a status) is thrown, never queued. Resolves `{ queued: true }` for a queued op.
 */
export function runner(options: RunnerOptions) {
  const newId = options.newId ?? (() => crypto.randomUUID());
  const now = options.now ?? Date.now;
  return async (request: QueuedRequest): Promise<unknown> => {
    const op: QueuedOp = { opId: newId(), request, queuedAt: now() };
    const only = options.sendOnly?.(request) ?? false;
    if (only || options.online()) {
      try {
        return await options.send(op);
      } catch (error) {
        if (only || statusOf(error) !== null) throw error;
      }
    }
    await options.store.add(op);
    return { queued: true };
  };
}
