import { Controller } from '@hotwired/stimulus';
import { defineWidgetController } from './widget.js';

/*
 * The widget's Stimulus controller "enabel--feedback--widget", loaded by StimulusBundle on pages with an import
 * map. Pages without one (error pages) load widget.js through standalone.js instead.
 */

/* stimulusFetch: 'lazy' */
export default defineWidgetController(Controller);
