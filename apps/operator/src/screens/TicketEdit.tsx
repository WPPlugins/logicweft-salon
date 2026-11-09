import { Alert, Badge, Button, Field, Sheet, Stepper, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { useEffect, useRef, useState } from 'react';
import { api } from '../api';
import { t, type Config } from '../config';
import type { Ticket } from './Checkout';

/** A product the counter can add (`GET checkout/products`). */
export interface CounterProduct {
  id: number;
  name: string;
  kind: 'service' | 'addon' | 'retail';
  sku: string;
  price: string;
  priceText: string;
  stock: number | null;
}

const fill = (text: string, ...values: (string | number)[]) => {
  let i = 0;
  return text.replace(/%(\d)\$[sd]|%[sd]/g, (match, n?: string) => String(values[n ? Number(n) - 1 : i++] ?? match));
};

const message = (e: unknown) => (e instanceof Error ? e.message : String(e));

/** The browser's barcode reader, where there is one (Chrome on Android). */
interface Detector {
  detect: (source: HTMLVideoElement) => Promise<{ rawValue: string }[]>;
}
const detectorClass = () => (globalThis as { BarcodeDetector?: new () => Detector }).BarcodeDetector;

/**
 * "Add service or product" (ADR-064): search by name, SKU or GTIN. A scanner types the code and Enter, and an exact
 * match is added at once; on devices with BarcodeDetector the camera can read it instead.
 */
export function AddSheet({ config, ticket, onClose, onChanged }: { config: Config; ticket: Ticket; onClose: () => void; onChanged: (next: Ticket, name: string) => void }) {
  const cx = useClasses();
  const [search, setSearch] = useState('');
  const [found, setFound] = useState<{ products: CounterProduct[]; exact: number } | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [scanning, setScanning] = useState(false);
  const video = useRef<HTMLVideoElement | null>(null);
  const Reader = detectorClass();

  const lookup = (term: string) => api<{ products: CounterProduct[]; exact: number }>(config, `logicweft-salon/v1/checkout/products?search=${encodeURIComponent(term)}`);

  useEffect(() => {
    let live = true;
    const timer = window.setTimeout(() => {
      lookup(search.trim())
        .then((r) => live && setFound(r ?? { products: [], exact: 0 }))
        .catch((e: unknown) => live && setProblem(message(e)));
    }, 250);
    return () => {
      live = false;
      window.clearTimeout(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- search is the input.
  }, [search]);

  const add = async (product: { id: number; name: string }) => {
    setBusy(true);
    setProblem(null);
    try {
      const next = await api<Ticket>(config, `logicweft-salon/v1/checkout/${ticket.id}/lines`, { method: 'POST', body: { product: product.id } });
      if (next) onChanged(next, product.name);
    } catch (e) {
      setProblem(message(e));
    } finally {
      setBusy(false);
    }
  };

  const addExact = async (term: string) => {
    const r = await lookup(term).catch(() => null);
    const product = r?.products.find((p) => p.id === r.exact) ?? (r?.products.length === 1 ? r.products[0] : undefined);
    if (product) await add(product);
    else setProblem(t(config, 'koScanNone'));
  };

  useEffect(() => {
    if (!scanning || !Reader) return;
    let stream: MediaStream | null = null;
    let timer = 0;
    let stopped = false;
    const reader = new Reader();
    navigator.mediaDevices
      .getUserMedia({ video: { facingMode: 'environment' } })
      .then((media) => {
        stream = media;
        if (!video.current || stopped) return;
        video.current.srcObject = media;
        void video.current.play();
        const tick = async () => {
          if (stopped || !video.current) return;
          const codes = await reader.detect(video.current).catch(() => []);
          if (codes[0]?.rawValue) {
            setScanning(false);
            await addExact(codes[0].rawValue);
            return;
          }
          timer = window.setTimeout(() => void tick(), 300);
        };
        void tick();
      })
      .catch(() => {
        setProblem(t(config, 'koScanFailed'));
        setScanning(false);
      });
    return () => {
      stopped = true;
      window.clearTimeout(timer);
      stream?.getTracks().forEach((track) => track.stop());
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- runs while scanning.
  }, [scanning]);

  const kind = (k: CounterProduct['kind']) => t(config, k === 'service' ? 'koKindService' : k === 'addon' ? 'koKindAddon' : 'koKindRetail');

  return (
    <Sheet
      open
      title={t(config, 'koAddTitle')}
      closeLabel={t(config, 'calClose')}
      onClose={onClose}
      footer={
        <Button variant="ghost" size="staff" onClick={onClose}>
          {t(config, 'calClose')}
        </Button>
      }
    >
      {problem && <Alert tone="danger" title={problem} />}
      <Field label={t(config, 'koSearch')} hint={t(config, 'koSearchHint')}>
        <input
          className={cx('input')}
          type="search"
          autoFocus
          autoComplete="off"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === 'Enter' && search.trim()) {
              e.preventDefault();
              void addExact(search.trim()).then(() => setSearch(''));
            }
          }}
        />
      </Field>
      {Reader && (
        <Button variant="secondary" size="staff" onClick={() => setScanning((s) => !s)}>
          {t(config, scanning ? 'koScanStop' : 'koScan')}
        </Button>
      )}
      {scanning && <video ref={video} className="lws-checkout-scan" muted playsInline aria-label={t(config, 'koScan')} />}
      {found && found.products.length === 0 && <p className="lws-muted">{t(config, 'koNoResults')}</p>}
      <ul className="lws-checkout-results">
        {found?.products.map((product) => (
          <li key={product.id}>
            <span>
              <strong>{product.name}</strong>
              <span className="lws-muted">{[kind(product.kind), product.sku, product.stock === null ? '' : fill(t(config, 'koStock'), product.stock)].filter(Boolean).join(' · ')}</span>
            </span>
            <span className="lws-checkout-num">{product.priceText}</span>
            <Button size="staff" variant="secondary" disabled={busy} onClick={() => void add(product)} aria-label={fill(t(config, 'koAddNamed'), product.name)}>
              {t(config, 'koAddItem')}
            </Button>
          </li>
        ))}
      </ul>
    </Sheet>
  );
}

/** A counter-added line's quantity and remove, for an editable ticket. */
export function LineControls({
  config,
  ticket,
  line,
  onChanged,
  onProblem,
}: {
  config: Config;
  ticket: Ticket;
  line: Ticket['lines'][number];
  onChanged: (next: Ticket) => void;
  onProblem: (text: string) => void;
}) {
  const [busy, setBusy] = useState(false);
  const send = async (method: 'PATCH' | 'DELETE', body?: unknown) => {
    setBusy(true);
    try {
      const next = await api<Ticket>(config, `logicweft-salon/v1/checkout/${ticket.id}/lines/${line.id}`, { method, body });
      if (next) onChanged(next);
    } catch (e) {
      onProblem(`${t(config, 'koEditFailed')}: ${message(e)}`);
    } finally {
      setBusy(false);
    }
  };
  return (
    <span className="lws-checkout-linectl lws-noprint">
      {line.kind === 'retail' && (
        <Stepper
          size="md"
          value={line.quantity}
          min={1}
          max={99}
          disabled={busy}
          label={fill(t(config, 'koQuantity'), line.name)}
          decreaseLabel={t(config, 'koLess')}
          increaseLabel={t(config, 'koMore')}
          onChange={(quantity) => void send('PATCH', { quantity })}
        />
      )}
      <Button variant="ghost" size="staff" disabled={busy} onClick={() => void send('DELETE')} aria-label={fill(t(config, 'koRemoveLine'), line.name)}>
        ×
      </Button>
    </span>
  );
}

/** One coupon per ticket (ADR-064): apply, or remove the one applied. */
export function Coupons({ config, ticket, onChanged, onProblem }: { config: Config; ticket: Ticket; onChanged: (next: Ticket) => void; onProblem: (text: string) => void }) {
  const cx = useClasses();
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const send = async (method: 'POST' | 'DELETE', value: string) => {
    setBusy(true);
    try {
      const next = await api<Ticket>(config, `logicweft-salon/v1/checkout/${ticket.id}/coupon`, { method, body: { code: value } });
      if (next) onChanged(next);
      setCode('');
    } catch (e) {
      onProblem(`${t(config, 'koEditFailed')}: ${message(e)}`);
    } finally {
      setBusy(false);
    }
  };
  if (ticket.coupons.length > 0) {
    return (
      <p className="lws-checkout-coupons lws-noprint">
        {ticket.coupons.map((c) => (
          <span key={c}>
            <Badge tone="info">{c}</Badge>{' '}
            <Button variant="ghost" size="staff" disabled={busy} onClick={() => void send('DELETE', c)} aria-label={fill(t(config, 'koRemoveCoupon'), c)}>
              ×
            </Button>
          </span>
        ))}
      </p>
    );
  }
  return (
    <div className="lws-checkout-coupon lws-noprint">
      <Field label={t(config, 'koCoupon')}>
        <input className={cx('input')} autoComplete="off" autoCapitalize="characters" value={code} onChange={(e) => setCode(e.target.value)} />
      </Field>
      <Button variant="secondary" size="staff" disabled={busy || !code.trim()} onClick={() => void send('POST', code.trim())}>
        {t(config, 'koApplyCoupon')}
      </Button>
    </div>
  );
}
