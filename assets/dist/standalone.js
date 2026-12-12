/*
 * Starts the feedback widget on a page that has no import map and no Stimulus application, such as an error
 * page. Loaded by <twig:Enabel:Feedback:StandaloneAssets />, which gives the URLs of the host's own Stimulus and
 * of the widget module on this script tag: module scripts cannot resolve "@hotwired/stimulus" without an import
 * map, so both are imported by URL. Nothing here can break the page: on any failure there is simply no widget
 * (it stays hidden, see the error mode of the widget).
 */

const IDENTIFIER = 'enabel--feedback--widget';

const script = document.querySelector('script[data-enabel-feedback-stimulus][data-enabel-feedback-widget]');
const widget = document.querySelector(`[data-controller~="${IDENTIFIER}"]`);

// A page with an import map starts the widget through StimulusBundle: starting it here as well would register
// the controller twice. Module scripts run after parsing, so every import map of the page is already there.
const hasImportMap = null !== document.querySelector('script[type="importmap"]');

if (script && widget && !hasImportMap) {
    Promise.all([
        import(script.dataset.enabelFeedbackStimulus),
        import(script.dataset.enabelFeedbackWidget),
    ])
        .then(([{ Application, Controller }, { defineWidgetController }]) => {
            Application.start().register(IDENTIFIER, defineWidgetController(Controller));
        })
        .catch((error) => {
            console.warn('Enabel feedback widget not started:', error);
        });
}
