import { createApp } from './server.js';

const http = createApp(process.env.MAUTIC_ORIGIN).listen(3000, '0.0.0.0');
process.on('SIGTERM', () => http.close());
