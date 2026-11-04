/**
 * The shared React components (core ADR-007 §4), ported from Plattivo's generic ones. Every class name comes
 * from the nearest `UiPrefix`; every word is a prop, so each plugin passes its own translations.
 */
export { Alert } from './Alert';
export { Badge, type Tone } from './Badge';
export { Bill, type BillLine } from './Bill';
export { Button, type ButtonProps } from './Button';
export { CartBar } from './CartBar';
export { Chip } from './Chip';
export { Field } from './Field';
export { Portal, PortalRootContext } from './Portal';
export { UiPrefix, useClasses, usePrefix, type ClassName } from './prefix';
export { SegmentedControl, type SegmentedItem } from './SegmentedControl';
export { Sheet, SheetPanel, type SheetPanelProps } from './Sheet';
export { Stepper } from './Stepper';
