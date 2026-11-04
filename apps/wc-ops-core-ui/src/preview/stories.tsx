import type { ReactElement } from 'react';
import {
  Alert,
  Badge,
  Bill,
  Button,
  CartBar,
  Chip,
  Field,
  SegmentedControl,
  SheetPanel,
  Stepper,
  useClasses,
  usePrefix,
  type Tone,
} from '../components';
import { sourceTokens } from '../tokens/build';

/**
 * The preview's stories (core ADR-007 §6): each shared component in its variants. The words are sample text for
 * the preview only; plugins pass their own translations.
 */
export interface Story {
  name: string;
  render: () => ReactElement;
}

export interface ComponentStories {
  /** Anchor id. */
  id: string;
  component: string;
  stories: Story[];
}

const noop = (): void => {};

const TONES: Tone[] = [
  'neutral',
  'info',
  'info-soft',
  'success',
  'success-soft',
  'warn',
  'warn-filled',
  'danger',
  'danger-soft',
  'unpaid',
  'outline',
];

function Row({ children }: { children: ReactElement | ReactElement[] }) {
  return <div className="preview__row">{children}</div>;
}

function Input({ id, placeholder }: { id?: string; placeholder?: string }) {
  const cx = useClasses();
  return <input id={id} className={cx('input')} placeholder={placeholder} />;
}

function Card({ variant, children }: { variant?: 'soft' | 'flat'; children: string }) {
  const cx = useClasses();
  return <div className={cx('card', variant && `card--${variant}`)}>{children}</div>;
}

function Swatches() {
  const cx = useClasses();
  const prefix = usePrefix();
  return (
    <div className="preview__swatches">
      {sourceTokens().color.tokens.map((token) => {
        const name = token.name.replace(/^wco-/, `${prefix}-`);
        return (
          <div key={name} className="preview__swatch">
            <span className="preview__chip" style={{ background: `var(--${name})` }} />
            <span className={cx('caption', 'mono')}>{name}</span>
          </div>
        );
      })}
    </div>
  );
}

function TypeScale() {
  const cx = useClasses();
  return (
    <div className="preview__stack">
      {sourceTokens()
        .type.groups.flatMap((group) => group.styles)
        .map((style) => {
          const name = style.name.replace(/^wco-/, '');
          return (
            <p key={name} className={cx(name)}>
              {name} · {style.fontSize}/{style.lineHeight}
            </p>
          );
        })}
    </div>
  );
}

export const STORIES: ComponentStories[] = [
  {
    id: 'tokens',
    component: 'Tokens',
    stories: [
      { name: 'Colours', render: () => <Swatches /> },
      { name: 'Type scale', render: () => <TypeScale /> },
    ],
  },
  {
    id: 'button',
    component: 'Button',
    stories: [
      {
        name: 'Variants',
        render: () => (
          <Row>
            <Button>Book now</Button>
            <Button variant="secondary">Save for later</Button>
            <Button variant="ghost">Change time</Button>
            <Button variant="danger">Cancel booking</Button>
            <Button variant="danger-filled">Mark no-show</Button>
            <Button disabled>Confirm</Button>
          </Row>
        ),
      },
      {
        name: 'Sizes',
        render: () => (
          <Row>
            <Button size="sm">Rebook</Button>
            <Button>Customer · 44px</Button>
            <Button size="staff">Staff · 56px</Button>
          </Row>
        ),
      },
      {
        name: 'Block with meta',
        render: () => (
          <Button block meta="₹1,800">
            Continue
          </Button>
        ),
      },
    ],
  },
  {
    id: 'badge',
    component: 'Badge',
    stories: [
      {
        name: 'Tones',
        render: () => (
          <Row>
            {TONES.map((tone) => (
              <Badge key={tone} tone={tone}>
                {tone}
              </Badge>
            ))}
          </Row>
        ),
      },
    ],
  },
  {
    id: 'chip',
    component: 'Chip',
    stories: [
      {
        name: 'States',
        render: () => (
          <Row>
            <Chip selected>All</Chip>
            <Chip>Hair</Chip>
            <Chip count={4}>Nails</Chip>
          </Row>
        ),
      },
    ],
  },
  {
    id: 'card',
    component: 'Card (CSS only)',
    stories: [
      {
        name: 'Styles',
        render: () => (
          <div className="preview__stack">
            <Card>Bordered</Card>
            <Card variant="soft">Soft</Card>
            <Card variant="flat">Flat</Card>
          </div>
        ),
      },
    ],
  },
  {
    id: 'stepper',
    component: 'Stepper',
    stories: [
      {
        name: 'Sizes and limits',
        render: () => (
          <Row>
            <Stepper value={2} onChange={noop} label="Quantity" decreaseLabel="Decrease" increaseLabel="Increase" />
            <Stepper
              value={0}
              size="sm"
              onChange={noop}
              label="Quantity at the minimum"
              decreaseLabel="Decrease"
              increaseLabel="Increase"
            />
            <Stepper
              value={3}
              max={3}
              onChange={noop}
              label="Quantity at the maximum"
              decreaseLabel="Decrease"
              increaseLabel="Increase"
            />
          </Row>
        ),
      },
    ],
  },
  {
    id: 'field',
    component: 'Field',
    stories: [
      {
        name: 'Hint and error',
        render: () => (
          <div className="preview__stack">
            <Field label="Phone" hint="We text your booking code here.">
              <Input placeholder="98765 43210" />
            </Field>
            <Field label="Name" error="Enter your name." required>
              <Input />
            </Field>
          </div>
        ),
      },
    ],
  },
  {
    id: 'segmented',
    component: 'SegmentedControl',
    stories: [
      {
        name: 'With counts',
        render: () => (
          <SegmentedControl
            label="Board"
            value="today"
            onChange={noop}
            items={[
              { id: 'today', label: 'Today', count: 12 },
              { id: 'queue', label: 'Walk-ins', count: 3 },
              { id: 'done', label: 'Done' },
            ]}
          />
        ),
      },
    ],
  },
  {
    id: 'alert',
    component: 'Alert',
    stories: [
      {
        name: 'Tones',
        render: () => (
          <div className="preview__stack">
            <Alert title="Day opened at 9:02" />
            <Alert tone="info" title="2 bookings need approval" description="They hold their slots until 6 pm." />
            <Alert
              tone="warn"
              title="Running 15 min late"
              actions={
                <Button variant="ghost" size="sm">
                  Notify clients
                </Button>
              }
            />
            <Alert tone="danger" title="Payment failed" description="The card was declined." />
          </div>
        ),
      },
    ],
  },
  {
    id: 'bill',
    component: 'Bill',
    stories: [
      {
        name: 'Lines and total',
        render: () => (
          <Bill
            totalLabel="Total"
            total="₹2,124.00"
            lines={[
              { label: 'Haircut', amount: '₹1,200.00' },
              { label: 'Hair spa', amount: '₹600.00' },
              { label: 'Member discount', amount: '−₹100.00', negative: true },
              { label: 'GST 18%', amount: '₹424.00', muted: true },
            ]}
          />
        ),
      },
    ],
  },
  {
    id: 'cartbar',
    component: 'CartBar',
    stories: [
      {
        name: 'Inline',
        render: () => (
          <CartBar
            inline
            count={2}
            total="₹1,800"
            label="Continue"
            ariaLabel="Continue, 2 services, ₹1,800"
            note="About 90 min"
            onClick={noop}
          />
        ),
      },
    ],
  },
  {
    id: 'sheet',
    component: 'Sheet',
    stories: [
      {
        name: 'Panel, inline',
        render: () => (
          <SheetPanel
            inline
            title="Reschedule"
            closeLabel="Close"
            onClose={noop}
            footer={<Button block>Move booking</Button>}
          >
            <p>Pick a new time. The client gets a message.</p>
          </SheetPanel>
        ),
      },
    ],
  },
];
