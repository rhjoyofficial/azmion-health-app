// The live connection (Reverb). A page that listens takes `useEcho` from here, so that only that page carries
// Echo and Pusher: together they are the size of a whole page, and the website never listens
// (site/site-start.test.ts). Never import '@laravel/echo-react' in app.tsx or in the kit's frame.
import { configureEcho, useEcho } from '@laravel/echo-react';

configureEcho({
    broadcaster: 'reverb',
});

export { useEcho };
