import { startStimulusApp } from '@symfony/stimulus-bridge';

export const app = startStimulusApp(require.context(
    '@symfony/stimulus-bridge/lazy-controller-loader!./controllers',
    true,
    /\.[jt]sx?$/
));

app.debug = false;
// Lu par le code qui retient un envoi trop tot (templates/_early_submit.html.twig).
window.Stimulus = app;
