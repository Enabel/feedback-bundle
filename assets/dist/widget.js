/*
 * Enabel Feedback widget: declare a bug or propose an improvement, then follow one's own requests.
 * This module imports nothing: it receives Stimulus' Controller class, so that it loads the same way on a page
 * with an import map (widget_controller.js) and on one without (standalone.js, error pages).
 * Talks only to the same-origin endpoints of the bundle (/_feedback), with the X-CSRF-Token header.
 * Every text that comes from the server is inserted with textContent, never as HTML.
 * An expired session: the host's firewall answers with a redirect to its login page, not with the bundle's 401.
 * Redirects are not followed (redirect: 'manual'); a redirect, a 401/403, or a success whose body is not the JSON
 * the call expects (a login page) all mean "the session has expired, reload the page", never "try again".
 */

const QUESTIONS = {
    bug: ['doing', 'happened', 'expected'],
    improvement: ['goal', 'blocker', 'idea'],
};
const REQUIRED_ANSWERS = 2;

// Path shown to the requester; "validated" is still "In testing" on their side.
const PROGRESS = ['new', 'accepted', 'in_progress', 'to_test', 'in_prod'];
const PROGRESS_STEP = { new: 0, accepted: 1, in_progress: 2, to_test: 3, validated: 3, in_prod: 4 };
// Settled without development: a positive end that never went through the path above.
const RESOLVED_PROGRESS = ['new', 'resolved'];
// The states nothing more is expected from: listed apart, folded. Any other one, a state unknown to this
// version included, is still being followed.
const CLOSED = ['in_prod', 'resolved', 'refused', 'not_a_bug'];
// Every state with its own badge colour (.fbk-state--*); any other one, unknown to this version, gets the neutral badge.
const STATES = [...Object.keys(PROGRESS_STEP), 'later', 'refused', 'not_a_bug', 'resolved'];

const MAX_FILES = 5;
const MAX_FILE_SIZE = 10 * 1024 * 1024;
const ACCEPTED_TYPES = [
    'image/png',
    'image/jpeg',
    'image/gif',
    'image/webp',
    'application/pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
];
const ACCEPTED_EXTENSIONS = /\.(png|jpe?g|gif|webp|pdf|docx|xlsx|pptx)$/i;
const REFERENCE = /^[A-Za-z0-9_-]{1,64}$/;

// Controllers connected to each widget element, in connection order; the first one is active (see connect()).
// Module-level: widget.js is the same module, at the same URL, on both loading paths.
const CLAIMS = new WeakMap();

// The methods the template binds with data-action: an inactive controller ignores them.
const ACTIONS = [
    'backToList', 'changeType', 'close', 'dragLeave', 'dragOver', 'drop', 'fieldInput', 'newDeclaration',
    'paste', 'pickFiles', 'reply', 'retryMine', 'showDeclare', 'showMine', 'submit', 'tabKeydown', 'toggle',
];

export function defineWidgetController(Controller) {
    const WidgetController = class extends Controller {
        static targets = [
            'fab', 'panel', 'tabDeclare', 'tabMine', 'count', 'declarePane', 'minePane',
            'form', 'question', 'drop', 'fileInput', 'files', 'filesError',
            'formError', 'formErrorText', 'retry', 'submit',
            'errorNotice', 'sent', 'sentTitle', 'sentErrors',
            'mineStatus', 'mineError', 'mineErrorText', 'mineRetry', 'list',
            'detail', 'detailReference', 'detailState', 'detailTitle', 'progress', 'thread',
            'replyForm', 'replyBody', 'replyError', 'replySubmit',
        ];

        static values = {
            declareUrl: String,
            listUrl: String,
            ticketUrl: String,
            csrfToken: String,
            route: String,
            error: Boolean,
            sentryEventId: String,
            locale: { type: String, default: 'en' },
            labels: Object,
        };

        initialize() {
            this.files = [];
            this.busy = false;
            this.mineAction = null;
            this.reference = null;
            this.listRequested = false;
            // The error page's event goes with the first bug declared from it, and only with that one.
            this.errorEventId = this.sentryEventIdValue || null;
        }

        // Two Stimulus applications can connect this controller to the same element: an error page rendered by
        // Turbo (the previous page's application still runs when standalone.js starts another one), or
        // standalone.js on a host that starts Stimulus without an import map. Only the first controller connected
        // to an element is active: the others ignore every action, own no listener and release nothing. When the
        // active one disconnects, the next one still connected takes over; once all are gone the element (or the
        // element that replaces it) is free again.
        connect() {
            const claims = CLAIMS.get(this.element) ?? [];
            CLAIMS.set(this.element, claims);
            claims.push(this);
            if (claims[0] === this) {
                this.activate();
            }
        }

        disconnect() {
            const claims = CLAIMS.get(this.element) ?? [];
            const index = claims.indexOf(this);
            if (-1 === index) {
                return;
            }
            claims.splice(index, 1);
            if (0 !== index) {
                return;
            }
            this.deactivate();
            claims[0]?.activate();
        }

        get active() {
            return CLAIMS.get(this.element)?.[0] === this;
        }

        activate() {
            // The widget is rendered hidden: its stylesheet comes with this controller, and on an error page
            // whose scripts fail there is no dead button.
            this.element.hidden = false;

            // A Bootstrap modal traps focus by listening to focusin on the document. While the panel is open
            // the widget keeps the focus; closed, it lets the host's trap work (Tab out of a modal).
            this.keepFocus = (event) => {
                if (!this.panelTarget.hidden) {
                    event.stopPropagation();
                }
            };
            this.onKeydown = (event) => this.keydown(event);
            this.element.addEventListener('focusin', this.keepFocus);
            this.element.addEventListener('keydown', this.onKeydown);

            // Turbo (when the host uses it) caches a snapshot of the page before leaving it. The buttons this
            // controller builds (list, files) lose their listeners in a snapshot: close and reset first. Without
            // Turbo the event never fires.
            this.onBeforeCache = () => this.resetForCache();
            document.addEventListener('turbo:before-cache', this.onBeforeCache);

            this.openDeepLink();
        }

        deactivate() {
            // Without a controller the button would be visible and dead; a successor's activate() shows it again.
            this.element.hidden = true;
            this.element.removeEventListener('focusin', this.keepFocus);
            this.element.removeEventListener('keydown', this.onKeydown);
            document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        }

        // What a restored snapshot must not show: an open panel, built buttons without listeners, pending files,
        // messages of a past call. What the user typed in the form stays.
        resetForCache() {
            this.panelTarget.hidden = true;
            this.fabTarget.setAttribute('aria-expanded', 'false');
            this.selectTab('declare');
            this.sentTarget.hidden = true;
            this.formTarget.hidden = false;
            this.files = [];
            this.renderFiles();
            this.filesErrorTarget.hidden = true;
            this.hideFormError();
            this.listTarget.replaceChildren();
            this.listTarget.hidden = false;
            this.detailTarget.hidden = true;
            this.threadTarget.replaceChildren();
            this.hideMineError();
            this.mineStatusTarget.textContent = '';
            this.replyErrorTarget.hidden = true;
            // A call still in flight must not leave disabled buttons in the snapshot (DOM only: this.busy is
            // the business of that call).
            for (const button of [this.submitTarget, this.retryTarget, this.replySubmitTarget]) {
                button.disabled = false;
                button.setAttribute('aria-busy', 'false');
            }
            this.submitTarget.textContent = this.label('form.submit');
            this.reference = null;
            this.mineAction = null;
            this.listRequested = false;
        }

        // Opening and closing

        toggle() {
            if (this.panelTarget.hidden) {
                this.open();
            } else {
                this.close();
            }
        }

        open() {
            this.panelTarget.hidden = false;
            this.fabTarget.setAttribute('aria-expanded', 'true');
            this.focusPane();
            this.preloadList();
        }

        // The count on the "My requests" tab is known as soon as the panel opens; a failure stays silent here.
        preloadList() {
            if (this.listRequested) {
                return;
            }
            this.listRequested = true;
            this.loadList({ silent: true });
        }

        close() {
            if (this.panelTarget.hidden) {
                return;
            }
            this.panelTarget.hidden = true;
            this.fabTarget.setAttribute('aria-expanded', 'false');
            this.fabTarget.focus();
        }

        keydown(event) {
            if (event.key !== 'Escape' || this.panelTarget.hidden) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            this.close();
        }

        focusPane() {
            if (!this.declarePaneTarget.hidden) {
                const target = this.sentTarget.hidden ? this.formTarget.querySelector('input[name="type"]:checked') : this.sentTitleTarget;
                target?.focus();

                return;
            }
            if (!this.detailTarget.hidden) {
                this.detailReferenceTarget.focus();

                return;
            }
            // The first thing that can take the focus: a request still being followed, else the folded block of closed ones.
            (this.listTarget.querySelector(':scope > li > button, summary') ?? this.tabMineTarget).focus();
        }

        // Tabs

        showDeclare() {
            this.selectTab('declare');
        }

        showMine() {
            this.selectTab('mine');
            this.backToList({ focus: false });
            this.tabMineTarget.focus();
        }

        selectTab(name) {
            const mine = name === 'mine';
            this.tabDeclareTarget.setAttribute('aria-selected', String(!mine));
            this.tabMineTarget.setAttribute('aria-selected', String(mine));
            this.tabDeclareTarget.tabIndex = mine ? -1 : 0;
            this.tabMineTarget.tabIndex = mine ? 0 : -1;
            this.declarePaneTarget.hidden = mine;
            this.minePaneTarget.hidden = !mine;
        }

        tabKeydown(event) {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
                return;
            }
            event.preventDefault();
            const toMine = event.key === 'End' || (event.key !== 'Home' && this.tabDeclareTarget.getAttribute('aria-selected') === 'true');
            if (toMine) {
                this.showMine();

                return;
            }
            this.showDeclare();
            this.tabDeclareTarget.focus();
        }

        // Declaration

        get type() {
            return this.formTarget.querySelector('input[name="type"]:checked')?.value === 'improvement' ? 'improvement' : 'bug';
        }

        get titleField() {
            return this.formTarget.elements.namedItem('title');
        }

        answerField(index) {
            return this.formTarget.elements.namedItem(`answer${index + 1}`);
        }

        changeType() {
            QUESTIONS[this.type].forEach((key, index) => {
                this.questionTargets[index].textContent = this.label(`question.${this.type}.${key}`);
                this.clearFieldError(this.answerField(index));
            });
            this.errorNoticeTarget.hidden = this.attachedEventId() === null;
        }

        // The Sentry event is attached to a bug only, and to the first declaration only.
        attachedEventId() {
            return this.type === 'bug' ? this.errorEventId : null;
        }

        // The widget sends its forms itself (submit, reply): host listeners on document, e.g. one that
        // relabels and disables every submit button, must not take its buttons over.
        async submit(event) {
            event.preventDefault();
            event.stopPropagation();
            if (this.busy || !this.validate()) {
                return;
            }

            this.setBusy(true);
            this.hideFormError();

            const answers = {};
            QUESTIONS[this.type].forEach((key, index) => {
                const value = this.answerField(index).value.trim();
                answers[key] = value === '' ? null : value;
            });

            let response;
            try {
                response = await this.request(this.declareUrlValue, {
                    method: 'POST',
                    json: {
                        type: this.type,
                        title: this.titleField.value.trim(),
                        answers,
                        url: window.location.href,
                        route: this.routeValue,
                        viewport: `${window.innerWidth}x${window.innerHeight}`,
                        sentryEventId: this.attachedEventId(),
                    },
                });
            } catch {
                // Network failure: nothing was recorded, the user can send again.
                this.showFormError(this.unavailableKept(), true);
                this.setBusy(false);

                return;
            }

            try {
                if (response.status === 201) {
                    // Recorded, whatever the body says: never offer to send it again.
                    await this.declared((await this.json(response))?.reference);

                    return;
                }
                await this.declareFailed(response);
            } finally {
                this.setBusy(false);
            }
        }

        async declared(reference) {
            this.errorEventId = null;
            const known = typeof reference === 'string' && reference !== '';
            const failures = known
                ? await this.upload(reference)
                : this.files.map((file) => ({ name: file.name, message: this.label('error.reference_unknown') }));
            this.showSent(known ? reference : null, failures);
            this.resetForm();
            this.loadList({ silent: true });
        }

        validate() {
            const required = [this.titleField];
            for (let index = 0; index < REQUIRED_ANSWERS; index++) {
                required.push(this.answerField(index));
            }

            let firstInvalid = null;
            required.forEach((field) => {
                this.clearFieldError(field);
                if (field.value.trim() === '') {
                    this.setFieldError(field, this.label('form.required'));
                    firstInvalid ??= field;
                }
            });
            firstInvalid?.focus();

            return firstInvalid === null;
        }

        async declareFailed(response) {
            if (response.status === 422) {
                const errors = (await this.json(response))?.errors ?? {};
                const unplaced = [];
                let firstInvalid = null;
                Object.entries(errors).forEach(([path, message]) => {
                    const field = this.fieldFor(path);
                    if (field === null) {
                        unplaced.push(String(message));

                        return;
                    }
                    this.setFieldError(field, String(message));
                    firstInvalid ??= field;
                });
                this.showFormError([this.label('error.invalid'), ...unplaced].join(' '), false);
                firstInvalid?.focus();

                return;
            }
            // A success other than 201 is the login page the firewall sent: nothing was recorded.
            if (this.sessionLost(response) || response.ok) {
                this.showFormError(this.label('error.session'), false);

                return;
            }
            if (response.status === 400) {
                this.showFormError(this.label('error.bad_request'), false);

                return;
            }
            this.showFormError(this.unavailableKept(), true);
        }

        fieldFor(path) {
            if (path === 'title') {
                return this.titleField;
            }
            const index = QUESTIONS[this.type].findIndex((key) => path === `answers.${key}`);

            return index === -1 ? null : this.answerField(index);
        }

        setFieldError(field, message) {
            field.setAttribute('aria-invalid', 'true');
            const error = this.fieldError(field);
            if (error) {
                error.textContent = message;
                error.hidden = false;
            }
        }

        clearFieldError(field) {
            field.removeAttribute('aria-invalid');
            const error = this.fieldError(field);
            if (error) {
                error.textContent = '';
                error.hidden = true;
            }
        }

        fieldError(field) {
            const id = field.getAttribute('aria-describedby');

            return id ? this.element.querySelector(`#${CSS.escape(id)}`) : null;
        }

        // A field fixed by the user loses its error message.
        fieldInput(event) {
            if (event.target.getAttribute('aria-invalid') === 'true') {
                this.clearFieldError(event.target);
            }
        }

        showFormError(message, retry) {
            this.formErrorTextTarget.textContent = message;
            this.retryTarget.hidden = !retry;
            this.formErrorTarget.hidden = false;
            this.formErrorTarget.scrollIntoView({ block: 'nearest' });
        }

        hideFormError() {
            this.formErrorTarget.hidden = true;
            this.formErrorTextTarget.textContent = '';
        }

        setBusy(busy) {
            this.busy = busy;
            this.submitTarget.disabled = busy;
            this.retryTarget.disabled = busy;
            this.submitTarget.setAttribute('aria-busy', String(busy));
            this.submitTarget.textContent = this.label(busy ? 'form.sending' : 'form.submit');
            this.filesTarget.querySelectorAll('button').forEach((button) => {
                button.disabled = busy;
            });
        }

        showSent(reference, failures) {
            this.formTarget.hidden = true;
            this.sentTarget.hidden = false;
            this.sentTitleTarget.textContent = reference === null ? this.label('sent.title_unknown') : this.label('sent.title', { reference });
            this.sentErrorsTarget.replaceChildren(...failures.map(({ name, message }) => this.node('li', '', this.label('sent.attachment_failed', { name, message }))));
            this.sentErrorsTarget.hidden = failures.length === 0;
            this.sentTitleTarget.focus();
        }

        newDeclaration() {
            this.sentTarget.hidden = true;
            this.formTarget.hidden = false;
            this.focusPane();
        }

        resetForm() {
            this.formTarget.reset();
            this.changeType();
            [this.titleField, this.answerField(0), this.answerField(1)].forEach((field) => this.clearFieldError(field));
            this.files = [];
            this.renderFiles();
            this.filesErrorTarget.hidden = true;
            this.hideFormError();
        }

        // Attachments: kept in the browser until the ticket exists, then sent one by one.

        paste(event) {
            const files = Array.from(event.clipboardData?.files ?? []);
            if (files.length === 0) {
                return;
            }
            event.preventDefault();
            this.addFiles(files.map((file) => this.named(file)));
        }

        dragOver(event) {
            if (!Array.from(event.dataTransfer?.types ?? []).includes('Files')) {
                return;
            }
            event.preventDefault();
            event.dataTransfer.dropEffect = 'copy';
            this.dropTarget.classList.add('fbk-drop--over');
        }

        dragLeave(event) {
            if (!this.formTarget.contains(event.relatedTarget)) {
                this.dropTarget.classList.remove('fbk-drop--over');
            }
        }

        drop(event) {
            const files = Array.from(event.dataTransfer?.files ?? []);
            this.dropTarget.classList.remove('fbk-drop--over');
            if (files.length === 0) {
                return;
            }
            event.preventDefault();
            this.addFiles(files);
        }

        pickFiles() {
            this.addFiles(Array.from(this.fileInputTarget.files ?? []));
            this.fileInputTarget.value = '';
        }

        addFiles(files) {
            const refused = [];
            files.forEach((file) => {
                if (this.files.length >= MAX_FILES) {
                    refused.push(this.label('form.files.too_many'));
                } else if (!ACCEPTED_TYPES.includes(file.type) && !ACCEPTED_EXTENSIONS.test(file.name)) {
                    refused.push(this.label('form.files.type', { name: file.name }));
                } else if (file.size > MAX_FILE_SIZE) {
                    refused.push(this.label('form.files.too_big', { name: file.name }));
                } else {
                    this.files.push(file);
                }
            });

            this.filesErrorTarget.textContent = [...new Set(refused)].join(' ');
            this.filesErrorTarget.hidden = refused.length === 0;
            this.renderFiles();
        }

        removeFile(index) {
            if (this.busy) {
                return;
            }
            this.files.splice(index, 1);
            this.renderFiles();
            this.filesErrorTarget.hidden = true;
            this.fileInputTarget.focus();
        }

        renderFiles() {
            this.filesTarget.replaceChildren(...this.files.map((file, index) => {
                const remove = this.node('button', 'fbk-file-remove', '×');
                remove.type = 'button';
                remove.setAttribute('aria-label', this.label('form.files.remove', { name: file.name }));
                remove.disabled = this.busy;
                remove.addEventListener('click', () => this.removeFile(index));

                return this.node('li', 'fbk-file', this.node('span', 'fbk-file-name', `${file.name} (${this.size(file.size)})`), remove);
            }));
            this.filesTarget.hidden = this.files.length === 0;
        }

        named(file) {
            if (file.name && file.name !== 'image.png') {
                return file;
            }
            const stamp = new Date().toISOString().replace(/\D/g, '').slice(0, 14);
            const extension = (file.type.split('/')[1] ?? 'png').replace('jpeg', 'jpg');

            return new File([file], `capture-${stamp}.${extension}`, { type: file.type });
        }

        async upload(reference) {
            const failures = [];
            for (const file of [...this.files]) {
                const body = new FormData();
                body.append('file', file, file.name);
                try {
                    const response = await this.request(`${this.ticketUrl(reference)}/attachments`, { method: 'POST', body });
                    if (response.status !== 201) {
                        failures.push({ name: file.name, message: await this.uploadError(response) });
                    }
                } catch {
                    failures.push({ name: file.name, message: this.label('error.attachment_unavailable') });
                }
            }

            return failures;
        }

        async uploadError(response) {
            if (this.sessionLost(response) || response.ok) {
                return this.label('error.session');
            }
            // Refused by the host's PHP (upload_max_filesize), before the bundle could relay it.
            if (response.status === 413) {
                return this.label('error.file_too_large');
            }
            // The host could not receive the file (partial upload, no temporary directory, disk full).
            if (response.status === 400 && (await this.json(response))?.error === 'upload_failed') {
                return this.label('error.upload_failed');
            }
            if (response.status !== 422) {
                return this.label('error.attachment_unavailable');
            }
            const errors = (await this.json(response))?.errors ?? {};

            return Object.values(errors).map(String).join(' ') || this.label('error.attachment_unavailable');
        }

        // My requests

        retryMine() {
            this.mineAction?.();
        }

        backToList({ focus = true } = {}) {
            this.detailTarget.hidden = true;
            this.listTarget.hidden = false;
            const reference = this.reference;
            this.reference = null;
            this.loadList().then(() => {
                if (!focus) {
                    return;
                }
                const item = Array.from(this.listTarget.querySelectorAll('button')).find((button) => button.dataset.reference === reference);
                // A closed request reached without unfolding the block (a link from an e-mail, or closed
                // meanwhile): unfold it, nothing inside a folded block can take the focus.
                const folded = item?.closest('details');
                if (folded && !folded.open) {
                    folded.open = true;
                    this.closedOpen = true;
                }
                (item ?? this.tabMineTarget).focus();
            });
        }

        async loadList({ silent = false } = {}) {
            this.listRequested = true;
            if (!silent) {
                this.mineAction = () => this.loadList();
                this.hideMineError();
                this.mineStatusTarget.textContent = this.label('mine.loading');
            }

            try {
                const response = await this.request(this.listUrlValue);
                const tickets = response.ok ? await this.json(response) : null;
                if (Array.isArray(tickets)) {
                    this.renderList(tickets);

                    return;
                }
                if (!silent) {
                    // A success that is not a list is the login page the firewall sent.
                    this.mineFailed(response.ok ? null : response);
                }
            } catch {
                if (!silent) {
                    this.showMineError(this.label('error.unavailable'), true);
                }
            }
        }

        renderList(tickets) {
            // What is still being followed first, the last one that moved on top; what is closed apart, folded,
            // so that a year of settled requests never hides the open ones.
            const open = tickets.filter((ticket) => !CLOSED.includes(ticket.state))
                .sort((a, b) => (Date.parse(b.updatedAt) || 0) - (Date.parse(a.updatedAt) || 0));
            const closed = tickets.filter((ticket) => CLOSED.includes(ticket.state));

            let status = '';
            if (tickets.length === 0) {
                status = this.label('mine.empty');
            } else if (open.length === 0) {
                status = this.label('mine.none_open');
            }
            this.mineStatusTarget.textContent = status;
            // The tab counts what is still being followed.
            this.countTarget.textContent = String(open.length);
            this.countTarget.hidden = open.length === 0;

            const items = open.map((ticket) => this.listItem(ticket));
            if (closed.length > 0) {
                const details = this.node('details', 'fbk-closed',
                    this.node('summary', 'fbk-closed-summary', this.label('mine.closed', { count: closed.length })),
                    this.node('ul', 'fbk-list', ...closed.map((ticket) => this.listItem(ticket))),
                );
                // Stays as the person left it when the list is drawn again (back from a ticket, a refresh).
                details.open = this.closedOpen === true;
                details.addEventListener('toggle', () => {
                    this.closedOpen = details.open;
                });
                items.push(this.node('li', '', details));
            }
            this.listTarget.replaceChildren(...items);
        }

        listItem(ticket) {
            const item = this.node('button', 'fbk-item',
                this.node('span', 'fbk-item-head', this.node('strong', 'fbk-ref', ticket.reference), this.stateBadge(ticket.state)),
                this.node('span', 'fbk-item-title', ticket.title),
                this.node('span', 'fbk-item-meta', `${this.typeLabel(ticket.type)} · ${this.date(ticket.createdAt)}`),
            );
            item.type = 'button';
            item.dataset.reference = ticket.reference;
            item.addEventListener('click', () => this.showTicket(ticket.reference));

            return this.node('li', '', item);
        }

        async showTicket(reference, { focus = true } = {}) {
            this.mineAction = () => this.showTicket(reference, { focus });
            this.selectTab('mine');
            this.hideMineError();
            this.listTarget.hidden = true;
            this.detailTarget.hidden = true;
            this.mineStatusTarget.textContent = this.label('mine.loading');

            try {
                const response = await this.request(this.ticketUrl(reference));
                if (!response.ok) {
                    this.mineFailed(response);

                    return;
                }
                const ticket = await this.json(response);
                if (ticket === null || typeof ticket !== 'object' || typeof ticket.reference !== 'string') {
                    // A success that is not a ticket is the login page the firewall sent.
                    this.mineFailed(null);

                    return;
                }
                this.renderDetail(ticket);
                if (focus) {
                    this.detailReferenceTarget.focus();
                }
            } catch {
                this.showMineError(this.label('error.unavailable'), true);
            }
        }

        renderDetail(ticket) {
            this.reference = ticket.reference;
            this.mineStatusTarget.textContent = '';
            this.detailTarget.hidden = false;
            this.detailReferenceTarget.textContent = ticket.reference;
            this.detailStateTarget.replaceWith(this.stateBadge(ticket.state, 'detailState'));
            this.detailTitleTarget.textContent = ticket.title;
            this.renderProgress(ticket.state);
            this.thread(Array.isArray(ticket.timeline) ? ticket.timeline : []);
            this.replyErrorTarget.hidden = true;
        }

        renderProgress(state) {
            const steps = state === 'resolved' ? RESOLVED_PROGRESS : PROGRESS;
            const current = state === 'resolved' ? steps.length - 1 : PROGRESS_STEP[state];
            // No path for the other closing states, nor for a state this version does not know.
            if (!Number.isInteger(current)) {
                this.progressTarget.replaceChildren();

                return;
            }
            this.progressTarget.replaceChildren(...steps.map((step, index) => {
                const item = this.node('li', `fbk-step${index < current ? ' fbk-step--done' : ''}${index === current ? ' fbk-step--current' : ''}`,
                    this.node('span', 'fbk-step-label', this.stateLabel(step)));
                if (index === current) {
                    item.setAttribute('aria-current', 'step');
                }

                return item;
            }));
        }

        thread(timeline) {
            this.threadTarget.replaceChildren(...timeline.map((entry) => {
                if (entry.kind === 'comment') {
                    const author = entry.mine ? this.label('detail.you') : String(entry.author ?? '');
                    const meta = this.node('span', 'fbk-msg-meta', this.node('strong', '', author), ` · ${this.date(entry.at, true)}`);

                    return this.node('li', `fbk-msg${entry.mine ? ' fbk-msg--mine' : ''}`, meta, this.node('span', 'fbk-msg-body', String(entry.body ?? '')));
                }
                const text = this.node('span', '', `${this.label('detail.state_changed', { state: this.stateLabel(entry.state) })} · ${this.date(entry.at, true)}`);
                if (entry.reason) {
                    text.append(this.node('span', 'fbk-event-reason', String(entry.reason)));
                }

                return this.node('li', 'fbk-event', text);
            }));
        }

        async reply(event) {
            event.preventDefault();
            event.stopPropagation();
            const reference = this.reference;
            const body = this.replyBodyTarget.value.trim();
            this.replyErrorTarget.hidden = true;
            if (reference === null || this.replySubmitTarget.disabled) {
                return;
            }
            if (body === '') {
                this.showReplyError(this.label('form.required'));
                this.replyBodyTarget.focus();

                return;
            }

            this.replySubmitTarget.disabled = true;
            this.replySubmitTarget.setAttribute('aria-busy', 'true');
            try {
                const response = await this.request(`${this.ticketUrl(reference)}/comments`, { method: 'POST', json: { body } });
                if (response.status === 201) {
                    this.replyBodyTarget.value = '';
                    await this.showTicket(reference, { focus: false });
                    this.replyBodyTarget.focus();

                    return;
                }
                this.showReplyError(await this.replyFailure(response));
            } catch {
                this.showReplyError(this.unavailableKept());
            } finally {
                this.replySubmitTarget.disabled = false;
                this.replySubmitTarget.setAttribute('aria-busy', 'false');
            }
        }

        async replyFailure(response) {
            if (response.status === 422) {
                return Object.values((await this.json(response))?.errors ?? {}).map(String).join(' ') || this.label('error.invalid');
            }
            if (this.sessionLost(response) || response.ok) {
                return this.label('error.session');
            }
            if (response.status === 400) {
                return this.label('error.bad_request');
            }

            return this.unavailableKept();
        }

        showReplyError(message) {
            this.replyErrorTarget.textContent = message;
            this.replyErrorTarget.hidden = false;
            this.replyErrorTarget.scrollIntoView({ block: 'nearest' });
        }

        // A null response: the call succeeded but did not answer the expected JSON (a login page).
        mineFailed(response) {
            this.mineStatusTarget.textContent = '';
            if (response === null || this.sessionLost(response)) {
                this.showMineError(this.label('error.session'), false);

                return;
            }
            if (response.status === 404) {
                this.showMineError(this.label('detail.not_found'), false);

                return;
            }
            this.showMineError(this.label('error.unavailable'), true);
        }

        showMineError(message, retry) {
            this.mineStatusTarget.textContent = '';
            this.mineErrorTextTarget.textContent = message;
            this.mineRetryTarget.hidden = !retry;
            this.mineErrorTarget.hidden = false;
            this.mineErrorTarget.scrollIntoView({ block: 'nearest' });
        }

        hideMineError() {
            this.mineErrorTarget.hidden = true;
        }

        // Deep link from an e-mail: ?feedback=<reference> opens the widget on that ticket.

        openDeepLink() {
            const url = new URL(window.location.href);
            const reference = url.searchParams.get('feedback');
            if (reference === null || !REFERENCE.test(reference)) {
                return;
            }
            url.searchParams.delete('feedback');
            window.history.replaceState(window.history.state, '', url);

            this.panelTarget.hidden = false;
            this.fabTarget.setAttribute('aria-expanded', 'true');
            this.showTicket(reference);
            this.preloadList();
        }

        // Helpers

        request(url, { method = 'GET', json = undefined, body = undefined } = {}) {
            const headers = { Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue };
            if (json !== undefined) {
                headers['Content-Type'] = 'application/json';
            }

            return fetch(url, {
                method,
                headers,
                body: json !== undefined ? JSON.stringify(json) : body,
                credentials: 'same-origin',
                // The endpoints never redirect: a redirect is the firewall sending an expired session to its login
                // page, possibly on another origin (where following it would make fetch reject).
                redirect: 'manual',
            });
        }

        // The session is gone: a redirect not followed (opaque, status 0), or the bundle's own 401 / 403.
        sessionLost(response) {
            return response.type === 'opaqueredirect' || response.status === 401 || response.status === 403;
        }

        // Only where the user typed something that is still there.
        unavailableKept() {
            return `${this.label('error.unavailable')} ${this.label('error.kept')}`;
        }

        async json(response) {
            try {
                return await response.json();
            } catch {
                return null;
            }
        }

        ticketUrl(reference) {
            return this.ticketUrlValue.replace('__reference__', encodeURIComponent(reference));
        }

        label(key, parameters = {}) {
            let text = this.labelsValue[key] ?? key;
            Object.entries(parameters).forEach(([name, value]) => {
                text = text.replaceAll(`%${name}%`, String(value));
            });

            return text;
        }

        stateLabel(state) {
            const label = this.labelsValue[`state.${state}`];
            if (typeof label === 'string' && label !== '') {
                return label;
            }
            // A state this version does not know (a newer Feedback server): its raw value, made readable.
            const raw = typeof state === 'string' ? state.replaceAll('_', ' ').trim() : '';

            return raw.charAt(0).toUpperCase() + raw.slice(1);
        }

        typeLabel(type) {
            return this.label(type === 'improvement' ? 'type.improvement.short' : 'type.bug');
        }

        stateBadge(state, target = null) {
            const badge = this.node('span', `fbk-state fbk-state--${STATES.includes(state) ? state : 'unknown'}`, this.stateLabel(state));
            if (target !== null) {
                badge.setAttribute(`data-${this.identifier}-target`, target);
            }

            return badge;
        }

        date(value, withTime = false) {
            const date = new Date(value);
            if (Number.isNaN(date.getTime())) {
                return '';
            }

            return new Intl.DateTimeFormat(this.localeValue, withTime ? { dateStyle: 'short', timeStyle: 'short' } : { dateStyle: 'medium' }).format(date);
        }

        size(bytes) {
            const megabytes = bytes >= 1024 * 1024;
            const format = new Intl.NumberFormat(this.localeValue, {
                style: 'unit',
                unit: megabytes ? 'megabyte' : 'kilobyte',
                unitDisplay: 'short',
                maximumFractionDigits: megabytes ? 1 : 0,
            });

            return format.format(megabytes ? bytes / (1024 * 1024) : Math.max(1, bytes / 1024));
        }

        // Builds an element whose text children are inserted as text nodes, never parsed as HTML.
        node(tag, className, ...children) {
            const element = document.createElement(tag);
            if (className) {
                element.className = className;
            }
            element.append(...children);

            return element;
        }
    };

    for (const name of ACTIONS) {
        const action = WidgetController.prototype[name];
        WidgetController.prototype[name] = function (...args) {
            return this.active ? action.apply(this, args) : undefined;
        };
    }

    return WidgetController;
}
