// Starts the gateway. Hostinger runs this file (npm start).
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { createApp, loadConfig } from './app.js';
import { Store } from './lib/store.js';

const HERE = path.dirname(fileURLToPath(import.meta.url));
try { process.loadEnvFile(path.join(HERE, '.env')); } catch { /* no .env file: use the real environment variables */ }

const config = loadConfig();
const app = createApp({ config, store: new Store(config.dataDir) });
const port = parseInt(process.env.PORT || '3000', 10);

app.listen(port, () => {
  console.log(`UPI gateway running on port ${port}`);
  if (app.locals.problems.length) console.warn('Missing settings:', app.locals.problems.join(', '));
});

// Keep checking pending payments in the background, even if the customer closed the page.
if (!app.locals.problems.length) setInterval(() => app.locals.sweep(), 15_000);
