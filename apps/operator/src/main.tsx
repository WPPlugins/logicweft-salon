import '../../ui/tokens.css';
import '../../ui/theme.css';
import '../../ui/components.css';
import './fonts.css';
import './app.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App } from './App';
import { readConfig } from './config';

const config = readConfig();
const root = document.getElementById('lws-operator');
if (root) {
  createRoot(root).render(
    <StrictMode>
      <App config={config} />
    </StrictMode>,
  );
}

if (config.swUrl && 'serviceWorker' in navigator) {
  void navigator.serviceWorker.register(config.swUrl, { scope: config.appPath });
}
