import { Badge, Button } from '@logicweft/wc-ops-core-ui/components';
import { t, type Config } from '../config';

/** Account: who is signed in, their role, the screens they can open, and Log out (ADR-014). */
export function Account({ config }: { config: Config }) {
  return (
    <section className="lws-op-screen" aria-labelledby="lws-account-title">
      <h1 id="lws-account-title" className="lws-display lws-op-title">
        {t(config, 'account')}
      </h1>
      <dl className="lws-op-facts">
        <dt className="lws-muted">{t(config, 'signedInAs')}</dt>
        <dd>{config.user.name}</dd>
        <dt className="lws-muted">{t(config, 'role')}</dt>
        <dd>
          <Badge>{config.user.role}</Badge>
        </dd>
      </dl>
      <h2 className="lws-op-subtitle">{t(config, 'yourScreens')}</h2>
      <ul className="lws-op-list">
        {config.screens.map((screen) => (
          <li key={screen.id}>{screen.label}</li>
        ))}
      </ul>
      <Button variant="secondary" size="staff" block onClick={() => window.location.assign(config.logoutUrl)}>
        {t(config, 'logOut')}
      </Button>
    </section>
  );
}
