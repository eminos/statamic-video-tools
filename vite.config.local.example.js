// Copy this file to vite.config.local.js and adjust for your local dev setup.
// vite.config.local.js is gitignored — never commit it.

export default {
  server: {
    host: '0.0.0.0',
    https: {
      // Example: Lando cert paths (adjust the container name to match your testbench)
      key: '/home/your-username/.lando/certs/app.statamicvideotoolstestbench.key',
      cert: '/home/your-username/.lando/certs/app.statamicvideotoolstestbench.crt',
    },
    hmr: {
      host: 'statamic-video-tools-testbench.test',
    },
    cors: true,
  },
};
