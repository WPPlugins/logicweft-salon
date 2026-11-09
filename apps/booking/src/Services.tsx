import { Badge, Button, Chip, useClasses } from '@logicweft/wc-ops-core-ui/components';
import { format, type ServiceLabels } from './config';
import { formatAmount } from './money';
import type { BasketLine, Menu, Service } from './menu';

/**
 * Step 1 (plan B2, design Booking · Services): category chips, service rows with Add/Added, a variant choice and the
 * add-ons of each added service. The basket is the parent's state (ADR-017).
 */
export function Services({
  menu,
  labels,
  category,
  onCategory,
  basket,
  onBasket,
}: {
  menu: Menu;
  labels: ServiceLabels;
  category: string;
  onCategory: (slug: string) => void;
  basket: BasketLine[];
  onBasket: (basket: BasketLine[]) => void;
}) {
  const cx = useClasses();
  const groups = menu.categories
    .map((c) => ({ ...c, services: menu.services.filter((s) => s.categories.includes(c.slug)) }))
    .filter((g) => g.services.length > 0);
  const uncategorised = menu.services.filter((s) => !s.categories.some((slug) => groups.some((g) => g.slug === slug)));
  if (uncategorised.length > 0) groups.push({ slug: '', name: labels.all, services: uncategorised });
  const shown = category ? groups.filter((g) => g.slug === category) : groups;

  const toggle = (service: Service) => {
    if (basket.some((l) => l.service === service.id)) {
      onBasket(basket.filter((l) => l.service !== service.id));
    } else {
      onBasket([...basket, { service: service.id, variant: service.variants[0]?.id ?? 0, addons: [] }]);
    }
  };
  // A service booked on its own takes the basket alone, either way round (ADR-069 §6).
  const lone = menu.services.find((s) => s.alone && basket.some((l) => l.service === s.id));
  const blocked = (service: Service) => (lone !== undefined && lone.id !== service.id) || (!!service.alone && basket.length > 0 && lone?.id !== service.id);
  const update = (id: number, change: Partial<BasketLine>) =>
    onBasket(basket.map((l) => (l.service === id ? { ...l, ...change } : l)));

  return (
    <div className={cx('booking__services')}>
      {groups.length > 1 && (
        <div className={cx('booking__chips')} role="group" aria-label={labels.categories}>
          <Chip selected={category === ''} onClick={() => onCategory('')}>
            {labels.all}
          </Chip>
          {groups
            .filter((g) => g.slug)
            .map((g) => (
              <Chip key={g.slug} selected={category === g.slug} onClick={() => onCategory(g.slug)}>
                {g.name}
              </Chip>
            ))}
        </div>
      )}
      {shown.map((group) => (
        <section key={group.slug || 'other'} className={cx('booking__group')}>
          {groups.length > 1 && <h3 className={cx('heading')}>{group.name}</h3>}
          <ul className={cx('booking__list')}>
            {group.services.map((service) => {
              const line = basket.find((l) => l.service === service.id);
              const variant = service.variants.find((v) => v.id === line?.variant);
              const addons = menu.addons.filter((a) => service.addons.includes(a.id));
              const duration = variant ? variant.duration : service.duration;
              const meta = [
                format(labels.minutes, duration),
                service.from && !variant ? format(labels.fromPrice, formatAmount(service.fromPrice, menu.currency)) : '',
                service.staff.length > 0 ? format(labels.withStaff, service.staff.join(', ')) : labels.anyStylist,
                service.alone ? (labels.alone ?? '') : '',
                service.description,
              ].filter(Boolean);
              const locked = !line && blocked(service);
              return (
                <li key={service.id} className={cx('booking__service', line && 'booking__service--added')}>
                  <div className={cx('booking__service-row')}>
                    <div className={cx('booking__service-text')}>
                      <p className={cx('booking__service-name')}>{service.name}</p>
                      <p className={cx('caption', 'muted')}>{meta.join(' · ')}</p>
                    </div>
                    <span className={cx('booking__price', 'tnum')}>
                      {formatAmount(variant ? variant.price : service.price, menu.currency)}
                    </span>
                    {line ? (
                      <Button
                        variant="ghost"
                        className={cx('booking__added')}
                        aria-pressed="true"
                        aria-label={format(labels.removeLabel, service.name)}
                        onClick={() => toggle(service)}
                      >
                        {labels.added}
                      </Button>
                    ) : (
                      <Button
                        variant="secondary"
                        aria-pressed="false"
                        aria-label={format(labels.addLabel, service.name)}
                        disabled={locked}
                        onClick={() => toggle(service)}
                      >
                        {labels.add}
                      </Button>
                    )}
                  </div>
                  {locked && service.alone && <p className={cx('caption', 'muted')}>{labels.aloneBlocked}</p>}
                  {line && service.variants.length > 1 && (
                    <div className={cx('booking__variants')} role="group" aria-label={`${service.name}: ${labels.variant}`}>
                      {service.variants.map((v) => (
                        <Chip key={v.id} selected={v.id === line.variant} onClick={() => update(service.id, { variant: v.id })}>
                          {v.name}
                        </Chip>
                      ))}
                    </div>
                  )}
                  {line && addons.length > 0 && (
                    <fieldset className={cx('booking__addons')}>
                      <legend className={cx('caption', 'muted')}>{labels.addons}</legend>
                      {addons.map((addon) => {
                        const checked = line.addons.includes(addon.id);
                        return (
                          <label key={addon.id} className={cx('booking__addon')}>
                            <input
                              type="checkbox"
                              checked={checked}
                              onChange={() =>
                                update(service.id, {
                                  addons: checked ? line.addons.filter((id) => id !== addon.id) : [...line.addons, addon.id],
                                })
                              }
                            />
                            <span>
                              {addon.name}
                              {addon.minutes > 0 && ` · ${format(labels.plusMinutes, addon.minutes)}`}
                            </span>
                            <span className={cx('tnum')}>+{formatAmount(addon.price, menu.currency)}</span>
                          </label>
                        );
                      })}
                    </fieldset>
                  )}
                </li>
              );
            })}
          </ul>
        </section>
      ))}
      {basket.length === 0 && <Badge tone="info-soft">{labels.basketEmpty}</Badge>}
      {lone && labels.aloneInBasket && (
        <p className={cx('caption', 'muted')} role="status">
          {format(labels.aloneInBasket, lone.name)}
        </p>
      )}
    </div>
  );
}
