import { canOpen, fromServer, screenComponents, type ServerScreen } from '@logicweft/wc-ops-core-ui';
import { Alert, UiPrefix } from '@logicweft/wc-ops-core-ui/components';
import { useEffect, useState, type ComponentType } from 'react';
import { routeOf, t, type Config } from './config';
import { useScheme } from './scheme';
import { Account } from './screens/Account';
import { Busy } from './screens/Busy';
import { Calendar } from './screens/Calendar';
import { Clients } from './screens/Clients';
import { Checkout } from './screens/Checkout';
import { DayClose } from './screens/DayClose';
import { MyDay } from './screens/MyDay';
import { Queue } from './screens/Queue';
import { Today } from './screens/Today';

export type ScreenComponent = ComponentType<{ config: Config }>;

/** Screen components by id; add-on script modules register theirs on the same `logicweft-salon` screens registry. */
export const screens = screenComponents<ScreenComponent>('logicweft-salon');
screens.register('today', Today);
screens.register('my-day', MyDay);
screens.register('calendar', Calendar);
screens.register('queue', Queue);
screens.register('busy', Busy);
screens.register('clients', Clients);
screens.register('checkout', Checkout);
screens.register('day-close', DayClose);
screens.register('account', Account);

/**
 * The shell: the server's screens (already filtered by capability) as tabs, the current route's screen,
 * and "not available" for a route the user cannot open, never a redirect (core ADR-001 §4). The server sends only
 * the user's screens, so a mistyped path and a screen outside the user's role look the same here: the words cover both.
 */
export function App({ config }: { config: Config }) {
  const [route, setRoute] = useState(() => routeOf(window.location.pathname, config.appPath));
  const { bar, more } = fromServer(config.screens);
  const first = bar[0] ?? more[0];

  useEffect(() => {
    const onPop = () => setRoute(routeOf(window.location.pathname, config.appPath));
    window.addEventListener('popstate', onPop);
    return () => window.removeEventListener('popstate', onPop);
  }, [config.appPath]);

  const go = (screen: ServerScreen) => {
    window.history.pushState(null, '', config.appPath + screen.path.slice(1));
    setRoute(screen.path);
  };

  const current = route === '/' ? first : config.screens.find((screen) => screen.path === route);
  const open = current && canOpen(current, config.caps) ? current : undefined;
  const Screen = open ? screens.get(open.id) : undefined;
  const scheme = useScheme(config.appearance?.mode);

  return (
    <UiPrefix value="lws">
      <div
        className={['lws-shell', 'lws-op', config.appearance?.fontClass ?? 'lws-font-lws'].join(' ')}
        data-theme={scheme === 'dark' ? 'dark' : undefined}
      >
        <main className="lws-op-main">
          {Screen ? (
            <Screen config={config} />
          ) : (
            <Alert tone="warn" title={t(config, 'noPermission')} description={t(config, 'noPermissionText')} />
          )}
        </main>
        {bar.length + more.length > 0 && (
          <nav className="lws-op-tabs" aria-label={t(config, 'screens')}>
            {[...bar, ...more].map((screen) => (
              <a
                key={screen.id}
                href={config.appPath + screen.path.slice(1)}
                className="lws-op-tab"
                aria-current={screen.id === open?.id ? 'page' : undefined}
                onClick={(event) => {
                  event.preventDefault();
                  go(screen);
                }}
              >
                {screen.label}
              </a>
            ))}
          </nav>
        )}
      </div>
    </UiPrefix>
  );
}
