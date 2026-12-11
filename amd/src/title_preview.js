// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Show the values chosen in the rule form in the blanks of each subplugin title, as the user fills the fields.
 *
 * Each blank is rendered by templates/editrule/subplugin_title.mustache with the names of its inputs, from
 * notificationplugin::finish_ui(). A blank whose inputs are empty shows the name of its field.
 *
 * @module     local_notificationsagent/title_preview
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getStrings} from 'core/str';

const SELECTORS = {
    BLANK: '[data-region="title-blank"]',
};

/** Core strings for the time inputs, singular then plural, keyed by the suffix of the input name. */
const UNITS = {
    days: ['day', 'days'],
    hours: ['hour', 'hours'],
    minutes: ['min', 'mins'],
};

/** Classes of a blank still waiting for a value, and of one showing it. */
const EMPTY_CLASSES = ['bg-secondary', 'text-dark'];
const FILLED_CLASSES = ['bg-primary', 'text-white'];

let unitStrings = {};

/**
 * The input names a blank shows.
 *
 * @param {HTMLElement} blank Blank of a title
 * @returns {String[]}
 */
const fieldNames = (blank) => (blank.dataset.fields || '').split(' ').filter(Boolean);

/**
 * The time unit of an input, from the suffix notificationplugin::get_ui_select_date() gives its name.
 *
 * @param {HTMLElement} input Form input
 * @returns {String|undefined}
 */
const unitOf = (input) => Object.keys(UNITS).find((unit) => input.name.endsWith('_' + unit));

/**
 * The text an input shows: the chosen options of a select, the value of a text field.
 *
 * @param {HTMLElement} input Form input
 * @returns {String}
 */
const inputText = (input) => {
    if (input.tagName === 'SELECT') {
        return [...input.selectedOptions]
            .filter((option) => option.value !== '')
            .map((option) => option.textContent.trim())
            .join(', ');
    }
    return input.value.trim();
};

/**
 * The text of a blank: a duration for the days, hours and minutes of a time field, the values joined otherwise.
 *
 * @param {HTMLElement[]} inputs The blank's inputs
 * @returns {String} Empty while nothing is chosen.
 */
const blankText = (inputs) => {
    const units = inputs.map(unitOf);
    if (inputs.length && units.every(Boolean)) {
        return inputs.map((input, index) => {
            const value = Number(input.value);
            if (!value) {
                return '';
            }
            const [singular, plural] = UNITS[units[index]];
            return input.value.trim() + ' ' + unitStrings[value === 1 ? singular : plural];
        }).filter(Boolean).join(' ');
    }
    return inputs.map(inputText).filter(Boolean).join(' ');
};

/**
 * Show in a blank the values of its inputs, or the name of its field while they are empty.
 *
 * @param {HTMLElement} blank Blank of a title
 */
const update = (blank) => {
    const form = blank.closest('form');
    if (!form) {
        return;
    }
    const inputs = fieldNames(blank)
        .map((name) => form.querySelector('[name="' + CSS.escape(name) + '"], [name="' + CSS.escape(name + '[]') + '"]'))
        .filter(Boolean);
    const text = blankText(inputs);
    blank.textContent = text || blank.dataset.label;
    EMPTY_CLASSES.forEach((name) => blank.classList.toggle(name, !text));
    FILLED_CLASSES.forEach((name) => blank.classList.toggle(name, !!text));
};

/**
 * Update the blanks that show the input an event came from.
 *
 * @param {Event} event Input or change event
 */
const refresh = (event) => {
    const name = event.target.name;
    if (!name) {
        return;
    }
    document.querySelectorAll(SELECTORS.BLANK).forEach((blank) => {
        if (fieldNames(blank).some((field) => field === name || field + '[]' === name)) {
            update(blank);
        }
    });
};

/**
 * Fill the blanks from the values the form opened with, and follow the user's changes.
 */
export const init = async() => {
    const blanks = document.querySelectorAll(SELECTORS.BLANK);
    if (!blanks.length) {
        return;
    }
    const keys = Object.values(UNITS).flat();
    const strings = await getStrings(keys.map((key) => ({key, component: 'moodle'})));
    unitStrings = Object.fromEntries(keys.map((key, index) => [key, strings[index]]));

    blanks.forEach(update);
    document.addEventListener('input', refresh);
    document.addEventListener('change', refresh);
};
