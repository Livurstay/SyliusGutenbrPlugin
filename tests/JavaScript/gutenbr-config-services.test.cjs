const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const template = readFileSync(path.join(__dirname, '../../templates/admin/gutenbr_config/form.html.twig'), 'utf8');
const productTemplate = readFileSync(path.join(__dirname, '../../templates/admin/product/translations.html.twig'), 'utf8');
const script = template.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replaceAll('{{ form.localeMap.vars.id|json_encode|raw }}', '"locale-field"')
    .replaceAll('{{ form.services.vars.id|json_encode|raw }}', '"services-field"');
const productScript = productTemplate.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replaceAll('{{ modal_id|json_encode|raw }}', '"modal"');

function element(dataset = {}) {
    return {
        dataset,
        disabled: false,
        value: '',
        textContent: '',
        children: [],
        style: {},
        get innerText() {
            if (this.children.length === 0) return this.textContent;
            return this.children.map((child) => {
                if (child.nodeType === 3) return child.nodeValue.replace(/\s+/g, ' ');
                if (child.tagName === 'BR') return '\n';
                const content = child.innerText ?? child.textContent;
                return ['BLOCKQUOTE', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'LI', 'P', 'PRE'].includes(child.tagName)
                    ? `\n${content}\n`
                    : content;
            }).join('');
        },
        classList: {
            classes: new Set(['d-none']),
            add(...names) { names.forEach((name) => this.classes.add(name)); },
            remove(...names) { names.forEach((name) => this.classes.delete(name)); },
            toggle(name, force) {
                if (force) this.classes.add(name);
                else this.classes.delete(name);
            },
        },
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
        getAttribute(name) { return this.attributes[name] ?? null; },
        options: [],
        listeners: {},
        addEventListener(name, callback) { this.listeners[name] = callback; },
        add(option) { this.options.push(option); },
        append(...children) {
            for (const child of children) {
                this.children.push(...(child.isDocumentFragment ? child.children : [child]));
            }
        },
        appendChild(child) { this.append(child); },
        replaceChildren(...children) { this.options = children; this.children = children; },
        querySelector() { return element(); },
        querySelectorAll(selector) {
            const matches = (node) => selector === '[data-gutenbr-values]'
                ? node.dataset.gutenbrValues !== undefined
                : node.dataset.gutenbrField !== undefined;
            return this.children.flatMap((child) => [
                ...(matches(child) ? [child] : []),
                ...child.querySelectorAll(selector),
            ]);
        },
    };
}

function setup(value, catalog = [], response = null) {
    const field = { value };
    const modal = element({ localeMapId: 'locale-field' });
    const sync = element({
        servicesUrl: '/services', apiError: 'API error', apiKeyMissing: 'Missing key',
        invalidServices: 'Invalid JSON', servicesUpdated: 'Updated', servicesUpToDate: 'Up to date',
        noServices: 'No remote services',
    });
    const error = element();
    const success = element();
    const selectors = {
        '[data-gutenbr-sync-services]': sync,
        '[data-gutenbr-services-error]': error,
        '[data-gutenbr-services-success]': success,
    };
    const document = {
        getElementById(id) {
            return { 'gutenbr-locale-modal': modal, 'services-field': field, 'locale-field': { value: '{}' } }[id];
        },
        querySelector(selector) { return selectors[selector]; },
    };
    let fetches = 0;
    const fetch = async () => {
        fetches += 1;
        return response || { ok: true, json: async () => ({ services: catalog }) };
    };
    vm.runInNewContext(script, { document, fetch, window: {} });

    return { field, sync, error, success, fetches: () => fetches };
}

function setupProductModal(fields, localeMap = {}, generationResult = { result: 'generated' }, generationResponse = null, draftId = null, historyGenerations = [], clipboardFailure = false, serviceIndexData = null, storage = new Map()) {
    const modal = element({
        servicesUrl: '/services', serviceUrlTemplate: '/services/__service_code__',
        generationUrlTemplate: '/generate/__service_code__', servicePlaceholder: 'Select a service',
        channelPlaceholder: 'Select a channel', noConfiguration: 'No configuration', noServices: 'No services',
        fieldsMissing: 'Fields missing', apiError: 'API error', fieldsManual: 'Manual fields',
        valuesLabel: 'Values', invalidValues: 'Invalid values', generationError: 'Generation error', generationUncertain: 'Result uncertain; check attempts',
        serviceNameMissing: 'Service name unavailable; update services', csrfToken: 'csrf-token',
        selectLanguage: 'Select a language', noLanguages: 'Configure languages', persistenceError: 'Save failed; copy result',
        selectDestination: 'Choose Product or Category',
        destinationProduct: 'Product', destinationCategory: 'Category',
        generationAuthenticationError: 'Check the API key', generationServiceError: 'Update services',
        generationRateLimitError: 'Wait before retrying', generationInvalidFieldsError: 'Check required fields',
        generationApiError: 'Gutenbr API unavailable', generationSuccess: 'Generation succeeded',
        creditsRemainingLabel: 'Credits remaining', serviceCostLabel: 'Cost',
    });
    modal.dataset.draftId = draftId ?? '';
    modal.dataset.draftInputId = draftId === null ? '' : 'draft-id';
    modal.id = 'modal';
    const draftInput = element();
    draftInput.value = draftId ?? '';
    const historyList = element();
    const history = element({
        url: '/history', empty: 'No generations', error: 'History failed', noResponses: 'No responses',
        copy: 'Copy', copied: 'Copied', copyError: 'Copy failed',
    });
    history.querySelector = (selector) => ({ '[data-gutenbr-history-list]': historyList })[selector];
    const historyModal = element();
    const historyResponses = element();
    historyModal.querySelector = (selector) => ({ '[data-gutenbr-history-responses]': historyResponses })[selector];
    const channelSelect = element();
    const serviceSelect = element();
    const channelWrapper = element();
    const fieldsContainer = element();
    const errorContainer = element();
    const notification = element();
    const notificationMessage = element();
    const dismissNotification = element();
    notification.querySelector = (selector) => ({
        '[data-gutenbr-notification-message]': notificationMessage,
        '[data-gutenbr-dismiss-notification]': dismissNotification,
    })[selector];
    const pageResult = element();
    const loadingOverlay = element();
    const serviceNameWarning = element();
    const modalTitle = element();
    modalTitle.textContent = 'Write with Gutenbr';
    const generateButton = element();
    const elements = {
        '[data-gutenbr-channel]': channelSelect,
        '[data-gutenbr-channel-wrapper]': channelWrapper,
        '[data-gutenbr-service]': serviceSelect,
        '[data-gutenbr-service-name-warning]': serviceNameWarning,
        '[data-gutenbr-modal-title]': modalTitle,
        '[data-gutenbr-fields]': fieldsContainer,
        '[data-gutenbr-error]': errorContainer,
        '[data-gutenbr-generate]': generateButton,
    };
    modal.querySelector = (selector) => elements[selector];
    modal.hideCount = 0;
    fieldsContainer.querySelector = (selector) => fieldsContainer.querySelectorAll(selector)[0] ?? null;
    const document = {
        getElementById(id) {
            return {
                modal,
                'modal-notification': notification,
                'modal-result': pageResult,
                'modal-loading': loadingOverlay,
                'modal-history': historyModal,
                'draft-id': draftInput,
            }[id] ?? null;
        },
        querySelector(selector) { return selector === '[data-gutenbr-history]' ? history : null; },
        createDocumentFragment() {
            const fragment = element();
            fragment.isDocumentFragment = true;
            return fragment;
        },
        createElement(tagName) {
            const node = element();
            node.tagName = tagName.toUpperCase();
            node.type = 'text';
            return node;
        },
        createTextNode(value) { return { nodeType: 3, nodeValue: value }; },
    };
    const requests = [];
    const fetchUrls = [];
    const fetch = async (url, options = {}) => {
        fetchUrls.push(String(url));
        if (options.method === 'POST') {
            requests.push(JSON.parse(options.body));
            if (typeof generationResponse === 'function') return generationResponse();
            return generationResponse ?? { ok: true, json: async () => generationResult };
        }
        if (String(url).includes('/history')) {
            return { ok: true, json: async () => historyGenerations };
        }
        if (new URL(String(url), 'https://example.test').pathname.startsWith('/services/')) {
            if (typeof fields === 'function') return fields(String(url));
            return { ok: true, json: async () => ({ service: { fields }, locale_map: localeMap }) };
        }

        return {
            ok: true,
            json: async () => typeof serviceIndexData === 'function'
                ? serviceIndexData(String(url))
                : serviceIndexData ?? ({
                channels: [{ code: 'WEB', name: 'Web Store' }],
                services: [{ code: 'SERVICE', name: 'Service' }],
            }),
        };
    };
    const clipboardWrites = [];
    class FakeFileReader {
        readAsDataURL(file) {
            if (file.failToRead) {
                this.error = new Error('read failed');
                this.onerror();
                return;
            }
            this.result = file.dataUrl;
            this.onload();
        }
    }
    class FakeDOMParser {
        parseFromString(source) {
            const body = { nodeType: 1, tagName: 'BODY', childNodes: [] };
            const stack = [body];
            const voidTags = new Set(['BR', 'HR', 'IMG', 'INPUT', 'META', 'LINK']);
            const entities = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", '#39': "'", nbsp: '\u00a0' };
            const tokens = source.match(/<!--[\s\S]*?-->|<[^>]*>|[^<]+/g) ?? [];

            for (const token of tokens) {
                if (token.startsWith('<!--')) continue;
                if (token.startsWith('</')) {
                    const tagName = token.slice(2).match(/^[a-z][\w-]*/i)?.[0]?.toUpperCase();
                    const index = stack.findIndex((node) => node.tagName === tagName);
                    if (index > 0) stack.length = index;
                    continue;
                }
                if (token.startsWith('<')) {
                    const tagName = token.slice(1).match(/^[a-z][\w-]*/i)?.[0]?.toUpperCase();
                    if (!tagName) continue;
                    const node = { nodeType: 1, tagName, childNodes: [] };
                    stack.at(-1).childNodes.push(node);
                    if (!voidTags.has(tagName) && !token.endsWith('/>')) stack.push(node);
                    continue;
                }
                const value = token.replace(/&(#\d+|#x[\da-f]+|[a-z]+);/gi, (match, entity) => {
                    if (entity.startsWith('#x')) return String.fromCodePoint(Number.parseInt(entity.slice(2), 16));
                    if (entity.startsWith('#')) return String.fromCodePoint(Number.parseInt(entity.slice(1), 10));
                    return entities[entity] ?? match;
                });
                stack.at(-1).childNodes.push({ nodeType: 3, nodeValue: value });
            }

            return { body };
        }
    }
    let randomCall = 0;
    vm.runInNewContext(productScript, {
        document, fetch, window: {
            location: { origin: 'https://example.test' },
            bootstrap: { Modal: { getOrCreateInstance: () => ({ hide() { modal.hideCount += 1; }, show() {} }) } },
        }, URL,
        DOMParser: FakeDOMParser,
        navigator: { clipboard: { async writeText(value) {
            if (clipboardFailure) throw new Error('clipboard unavailable');
            clipboardWrites.push(value);
        } } },
        crypto: { getRandomValues(bytes) { bytes.forEach((_, index) => { bytes[index] = index + randomCall; }); randomCall += 1; return bytes; } },
        sessionStorage: {
            getItem(key) { return storage.get(key) ?? null; },
            setItem(key, value) { storage.set(key, String(value)); },
            removeItem(key) { storage.delete(key); },
        },
        Option: class { constructor(text, value) { this.text = text; this.value = value; } },
        FileReader: FakeFileReader,
    });

    return {
        modal,
        history,
        historyList,
        channelSelect,
        draftInput,
        serviceSelect,
        fieldsContainer,
        errorContainer,
        notification,
        notificationMessage,
        dismissNotification,
        resultContainer: pageResult,
        loadingOverlay,
        generateButton,
        modalTitle,
        requests,
        fetchUrls,
        clipboardWrites,
        async loadInputs() {
            modal.listeners['show.bs.modal']();
            await new Promise((resolve) => setImmediate(resolve));
            serviceSelect.value = 'SERVICE';
            await serviceSelect.listeners.change();
        },
        async generate() {
            await generateButton.listeners.click();
        },
        async showHistory() {
            await history.listeners['show.bs.dropdown']();
        },
        async openHistoryResponse(responseIndex = 0) {
            historyList.children[0].listeners.click();
            await new Promise((resolve) => setImmediate(resolve));
            return {
                text: historyResponses.children[responseIndex].children[0],
                copy: historyResponses.children[responseIndex].children[1],
            };
        },
    };
}

test('configuration has no separate enable action', () => {
    assert.doesNotMatch(template, /data-gutenbr-enable-services/);
});

test('a taxon draft retains its id in history and sends valid manual JSON fields', async () => {
    const draftId = 'a'.repeat(32);
    const context = setupProductModal(null, {}, { result: 'generated' }, null, draftId);
    await context.loadInputs();
    context.fieldsContainer.querySelector('[data-gutenbr-values]').value = '{"name":"New taxon"}';

    await context.showHistory();
    await context.generate();

    assert.equal(context.draftInput.value, draftId);
    assert.ok(context.fetchUrls.some((url) => url.endsWith(`/history?draft_id=${draftId}`)));
    assert.deepEqual(context.requests, [{ channel_code: 'WEB', fields: { name: 'New taxon' }, request_key: '000102030405060708090a0b0c0d0e0f', draft_id: draftId }]);
});

test('a new taxon draft initializes an id only when its hidden field is empty', () => {
    const context = setupProductModal(null, {}, { result: 'generated' }, null, '');

    assert.equal(context.draftInput.value, '000102030405060708090a0b0c0d0e0f');
    assert.equal(context.modal.dataset.draftId, context.draftInput.value);
});

test('a network failure retains the request key for retry and success renews it', async () => {
    const storage = new Map();
    let attempts = 0;
    const context = setupProductModal([{ name: 'title' }], {}, undefined, () => {
        attempts += 1;
        if (attempts === 1) throw new Error('Network failed');
        return { ok: true, json: async () => ({ result: 'generated' }) };
    }, null, [], false, null, storage);
    await context.loadInputs();
    context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0].value = 'A title';

    await context.generate();
    const firstKey = context.requests[0].request_key;
    assert.match(firstKey, /^[0-9a-f]{32}$/);
    assert.equal(storage.get('gutenbr-request-modal'), firstKey);
    assert.equal(context.notificationMessage.textContent, 'Result uncertain; check attempts');

    await context.generate();
    assert.equal(context.requests[1].request_key, firstKey);
    assert.equal(storage.has('gutenbr-request-modal'), false);
    assert.equal(context.notificationMessage.textContent, 'Generation succeeded');

    await context.generate();
    assert.match(context.requests[2].request_key, /^[0-9a-f]{32}$/);
    assert.notEqual(context.requests[2].request_key, firstKey);
    assert.equal(storage.has('gutenbr-request-modal'), false);
});

test('history renders formatted HTML safely and copies normalized paragraph breaks', async () => {
    const context = setupProductModal(null, {}, undefined, null, null, [{
        serviceName: 'Writer', createdAt: '2025-01-01T00:00:00Z',
        responses: ['<p>First paragraph</p>\n\n<p>Second<br>line</p>'],
    }]);
    await context.showHistory();
    const { copy } = await context.openHistoryResponse();

    await copy.listeners.click();

    assert.equal(context.clipboardWrites[0], 'First paragraph\n\nSecond\nline');
    assert.equal(copy.textContent, 'Copied');
});

test('history preserves plain-text line breaks and removes unsafe HTML content', async () => {
    const context = setupProductModal(null, {}, undefined, null, null, [{
        serviceName: 'Writer', createdAt: '2025-01-01T00:00:00Z',
        responses: ['Line one\nLine two\n\nThird line', '<p>Safe &amp; sound</p><script>unsafe()</script><strong onclick="unsafe()">bold</strong>'],
    }]);
    await context.showHistory();
    const plain = await context.openHistoryResponse();

    await plain.copy.listeners.click();

    assert.equal(context.clipboardWrites[0], 'Line one\nLine two\n\nThird line');
    assert.equal(plain.text.style.whiteSpace, 'pre-wrap');

    await context.showHistory();
    const { text, copy } = await context.openHistoryResponse(1);
    await copy.listeners.click();

    assert.equal(context.clipboardWrites[1], 'Safe & sound\nbold');
    assert.deepEqual(text.children.filter((child) => child.tagName).map((child) => child.tagName), ['P', 'STRONG']);
    assert.equal(text.children[1].attributes.onclick, undefined);
});

test('history reports clipboard errors', async () => {
    const context = setupProductModal(null, {}, undefined, null, null, [{
        serviceName: 'Writer', createdAt: '2025-01-01T00:00:00Z', responses: ['Plain response'],
    }], true);
    await context.showHistory();
    const { copy } = await context.openHistoryResponse();

    await copy.listeners.click();

    assert.equal(copy.textContent, 'Copy failed');
});

test('synchronization preserves activation states, refreshes cached metadata, and adds services without altering targets', async () => {
    const initial = {
        OLD: { enabled: false, target: 'product.title', category: { code: 'old-category', name: 'Old category' }, name: 'Old name', fields: ['old'] },
        ACTIVE: { enabled: true, target: null, name: 'Active cached', fields: ['keep this definition'] },
        OMITTED: { enabled: false, target: null, fields: ['keep disabled'] },
    };
    const catalog = [
        { code: 'OLD', name: 'Description', category: { code: 'product', name: 'Product', source: 'catalog' }, fields: [{ name: 'title' }] },
        { code: 'NEW', name: 'New service', category: { code: 'seo', name: 'SEO' }, fields: [] },
    ];
    const context = setup(JSON.stringify(initial), catalog);
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), {
        OLD: { enabled: false, target: 'product.title', category: { code: 'product', name: 'Product', source: 'catalog' }, name: 'Description', fields: [{ name: 'title' }] },
        ACTIVE: initial.ACTIVE,
        OMITTED: initial.OMITTED,
        NEW: { enabled: true, target: null, category: { code: 'seo', name: 'SEO' }, name: 'New service', fields: [] },
    });
    assert.equal(context.success.textContent, 'Updated');
    assert.equal(context.sync.disabled, false);
});

test('synchronization stores valid service costs, including zero, without removing costs when the API omits them', async () => {
    const initial = JSON.stringify({
        ZERO: { enabled: true, target: null, cost: 2 },
        RETAINED: { enabled: true, target: null, cost: 5 },
    });
    const context = setup(initial, [
        { code: 'ZERO', name: 'Zero cost', fields: [], cost: 0 },
        { code: 'RETAINED', name: 'Retained cost', fields: [] },
        { code: 'NEW', name: 'New service', fields: [], cost: 3 },
    ]);

    await context.sync.listeners.click();

    assert.deepEqual(JSON.parse(context.field.value), {
        ZERO: { enabled: true, target: null, cost: 0, name: 'Zero cost', fields: [] },
        RETAINED: { enabled: true, target: null, cost: 5, name: 'Retained cost', fields: [] },
        NEW: { enabled: true, target: null, name: 'New service', fields: [], cost: 3 },
    });
});

test('the service picker shows costs and the selected channel balance in the modal title', async () => {
    const context = setupProductModal(null, {}, undefined, null, null, [], false, {
        balance: 0,
        channels: [{ code: 'WEB', name: 'Web Store' }],
        services: [{ code: 'SERVICE', name: 'Service', cost: 2 }],
    });

    await context.loadInputs();

    assert.equal(context.modalTitle.textContent, 'Write with Gutenbr (Credits remaining: 0)');
    assert.deepEqual(context.serviceSelect.options.map(({ text, value }) => [text, value]), [
        ['Select a service', ''],
        ['Service (Cost: 2)', 'SERVICE'],
    ]);
});

test('a late response from a previous channel cannot replace the current balance or services', async () => {
    let resolveWebResponse;
    const channels = [{ code: 'WEB', name: 'Web Store' }, { code: 'ADMIN', name: 'Admin Store' }];
    const context = setupProductModal(null, {}, undefined, null, null, [], false, (url) => {
        const selectedChannel = new URL(url).searchParams.get('channel_code');
        if (selectedChannel === null) return { channels, services: [] };
        if (selectedChannel === 'WEB') {
            return new Promise((resolve) => { resolveWebResponse = resolve; });
        }

        return { channels, balance: 12, services: [{ code: 'ADMIN_SERVICE', name: 'Admin service', cost: 1 }] };
    });

    await context.modal.listeners['show.bs.modal']();
    context.channelSelect.value = 'WEB';
    const webRequest = context.channelSelect.listeners.change();
    await new Promise((resolve) => setImmediate(resolve));
    context.channelSelect.value = 'ADMIN';
    await context.channelSelect.listeners.change();

    assert.equal(context.modalTitle.textContent, 'Write with Gutenbr (Credits remaining: 12)');
    assert.deepEqual(context.serviceSelect.options.map(({ text, value }) => [text, value]), [
        ['Select a service', ''],
        ['Admin service (Cost: 1)', 'ADMIN_SERVICE'],
    ]);

    resolveWebResponse({ channels, balance: 99, services: [{ code: 'WEB_SERVICE', name: 'Web service', cost: 99 }] });
    await webRequest;

    assert.equal(context.modalTitle.textContent, 'Write with Gutenbr (Credits remaining: 12)');
    assert.deepEqual(context.serviceSelect.options.map(({ text, value }) => [text, value]), [
        ['Select a service', ''],
        ['Admin service (Cost: 1)', 'ADMIN_SERVICE'],
    ]);
});

test('a late field response from a previously selected service cannot replace the current fields', async () => {
    let resolveFirst;
    const responseFor = (fields) => ({ ok: true, json: async () => ({ service: { fields } }) });
    const context = setupProductModal((url) => new URL(url).pathname.endsWith('/SERVICE_A')
        ? new Promise((resolve) => { resolveFirst = resolve; })
        : responseFor([{ name: 'current' }]), {}, undefined, null, null, [], false, {
        channels: [{ code: 'WEB', name: 'Web Store' }],
        services: [{ code: 'SERVICE_A', name: 'Service A' }, { code: 'SERVICE_B', name: 'Service B' }],
    });
    await context.modal.listeners['show.bs.modal']();
    context.serviceSelect.value = 'SERVICE_A';
    const firstRequest = context.serviceSelect.listeners.change();
    assert.equal(context.generateButton.disabled, true);

    context.serviceSelect.value = 'SERVICE_B';
    await context.serviceSelect.listeners.change();
    assert.deepEqual(context.fieldsContainer.querySelectorAll('[data-gutenbr-field]').map((input) => input.dataset.gutenbrField), ['current']);
    assert.equal(context.generateButton.disabled, false);

    resolveFirst(responseFor([{ name: 'obsolete' }]));
    await firstRequest;

    assert.deepEqual(context.fieldsContainer.querySelectorAll('[data-gutenbr-field]').map((input) => input.dataset.gutenbrField), ['current']);
    assert.equal(context.generateButton.disabled, false);
});

test('a late field error from a previously selected service is ignored', async () => {
    let rejectFirst;
    const responseFor = (fields) => ({ ok: true, json: async () => ({ service: { fields } }) });
    const context = setupProductModal((url) => new URL(url).pathname.endsWith('/SERVICE_A')
        ? new Promise((resolve, reject) => { rejectFirst = reject; })
        : responseFor([{ name: 'current' }]), {}, undefined, null, null, [], false, {
        channels: [{ code: 'WEB', name: 'Web Store' }],
        services: [{ code: 'SERVICE_A', name: 'Service A' }, { code: 'SERVICE_B', name: 'Service B' }],
    });
    await context.modal.listeners['show.bs.modal']();
    context.serviceSelect.value = 'SERVICE_A';
    const firstRequest = context.serviceSelect.listeners.change();

    context.serviceSelect.value = 'SERVICE_B';
    await context.serviceSelect.listeners.change();
    rejectFirst(new Error('obsolete failure'));
    await firstRequest;

    assert.equal(context.errorContainer.textContent, '');
    assert.equal(context.generateButton.disabled, false);
    assert.deepEqual(context.fieldsContainer.querySelectorAll('[data-gutenbr-field]').map((input) => input.dataset.gutenbrField), ['current']);
});

test('a channel change invalidates pending fields and keeps manual JSON available for the new channel', async () => {
    let resolveWeb;
    const responseFor = (fields) => ({ ok: true, json: async () => ({ service: { fields } }) });
    const context = setupProductModal((url) => new URL(url).pathname.endsWith('/WEB_SERVICE')
        ? new Promise((resolve) => { resolveWeb = resolve; })
        : responseFor('not valid JSON'), {}, undefined, null, null, [], false, (url) => {
        const channel = new URL(url).searchParams.get('channel_code');
        return {
            channels: [{ code: 'WEB', name: 'Web Store' }, { code: 'ADMIN', name: 'Admin Store' }],
            services: channel === null ? [] : [{ code: `${channel}_SERVICE`, name: `${channel} service` }],
        };
    });
    await context.modal.listeners['show.bs.modal']();
    context.channelSelect.value = 'WEB';
    await context.channelSelect.listeners.change();
    context.serviceSelect.value = 'WEB_SERVICE';
    const webRequest = context.serviceSelect.listeners.change();

    context.channelSelect.value = 'ADMIN';
    await context.channelSelect.listeners.change();
    assert.equal(context.fieldsContainer.children.length, 0);
    assert.equal(context.generateButton.disabled, true);
    resolveWeb(responseFor([{ name: 'obsolete' }]));
    await webRequest;
    assert.equal(context.fieldsContainer.children.length, 0);
    assert.equal(context.generateButton.disabled, true);

    context.serviceSelect.value = 'ADMIN_SERVICE';
    await context.serviceSelect.listeners.change();
    const manualValues = context.fieldsContainer.querySelector('[data-gutenbr-values]');
    assert.ok(manualValues);
    assert.equal(context.generateButton.disabled, false);
    manualValues.value = '{"title":"Admin title"}';
    await context.generate();
    assert.deepEqual(context.requests[0], {
        channel_code: 'ADMIN',
        fields: { title: 'Admin title' },
        request_key: '000102030405060708090a0b0c0d0e0f',
    });
});

test('deselecting a service invalidates its pending fields and prevents generation', async () => {
    let resolveFields;
    const context = setupProductModal(() => new Promise((resolve) => { resolveFields = resolve; }));
    await context.modal.listeners['show.bs.modal']();
    context.serviceSelect.value = 'SERVICE';
    const request = context.serviceSelect.listeners.change();
    await context.generate();
    assert.deepEqual(context.requests, []);

    context.serviceSelect.value = '';
    await context.serviceSelect.listeners.change();
    resolveFields({ ok: true, json: async () => ({ service: { fields: [{ name: 'obsolete' }] } }) });
    await request;

    assert.equal(context.fieldsContainer.children.length, 0);
    assert.equal(context.generateButton.disabled, true);
    await context.generate();
    assert.deepEqual(context.requests, []);
});

test('closing the modal invalidates a pending field response', async () => {
    let resolveFields;
    const context = setupProductModal(() => new Promise((resolve) => { resolveFields = resolve; }));
    await context.modal.listeners['show.bs.modal']();
    context.serviceSelect.value = 'SERVICE';
    const request = context.serviceSelect.listeners.change();
    let prevented = false;
    context.modal.listeners['hide.bs.modal']({ preventDefault() { prevented = true; } });
    resolveFields({ ok: true, json: async () => ({ service: { fields: [{ name: 'obsolete' }] } }) });
    await request;

    assert.equal(prevented, false);
    assert.equal(context.fieldsContainer.children.length, 0);
    assert.equal(context.generateButton.disabled, true);
});

test('a current field-loading failure keeps generation disabled', async () => {
    const context = setupProductModal(() => ({ ok: false, json: async () => ({}) }));
    await context.loadInputs();

    assert.equal(context.errorContainer.textContent, 'API error');
    assert.equal(context.generateButton.disabled, true);
    await context.generate();
    assert.deepEqual(context.requests, []);
});

test('the service picker remains usable when balance and cost are unavailable', async () => {
    const context = setupProductModal(null, {}, undefined, null, null, [], false, {
        channels: [{ code: 'WEB', name: 'Web Store' }],
        services: [{ code: 'SERVICE', name: 'Service', cost: null }],
    });

    await context.modal.listeners['show.bs.modal']();

    assert.equal(context.modalTitle.textContent, 'Write with Gutenbr');
    assert.deepEqual(context.serviceSelect.options.map(({ text, value }) => [text, value]), [
        ['Select a service', ''],
        ['Service', 'SERVICE'],
    ]);
});

test('synchronization preserves configured activation states when the remote catalog is empty', async () => {
    const initial = { OLD: { enabled: false, target: 'product.title' } };
    const context = setup(JSON.stringify(initial));
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), { OLD: { enabled: false, target: 'product.title' } });
    assert.equal(context.success.textContent, 'Up to date');
});

test('synchronization reports an unchanged active configuration and cached definition', async () => {
    const category = { code: 'product', name: 'Product', source: 'catalog' };
    const initial = JSON.stringify({ OLD: { enabled: true, target: 'product.title', category, name: 'Description', fields: [] } });
    const context = setup(initial, [{ code: 'OLD', name: 'Description', category, fields: [] }]);
    await context.sync.listeners.click();
    assert.equal(context.field.value, initial);
    assert.equal(context.success.textContent, 'Up to date');
});

test('synchronization keeps a stored service name when the API no longer provides one', async () => {
    const initial = JSON.stringify({ OLD: { enabled: true, target: null, category: { code: 'seo', name: 'SEO' }, name: 'Stored name', fields: ['old'] } });
    const context = setup(initial, [{ code: 'OLD', name: null, fields: ['updated'] }]);
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), {
        OLD: { enabled: true, target: null, category: { code: 'seo', name: 'SEO' }, name: 'Stored name', fields: ['updated'] },
    });
});

test('synchronization updates a service category without changing it when the API omits it', async () => {
    const initial = JSON.stringify({ OLD: { enabled: true, target: null, category: { code: 'product', name: 'Product' }, fields: [] } });
    const apiCategory = { code: 'seo', name: 'SEO', source: 'detail' };
    const context = setup(initial, [{ code: 'OLD', name: null, category: apiCategory, fields: [] }]);
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), {
        OLD: { enabled: true, target: null, category: apiCategory, fields: [] },
    });

    const missingCategory = setup(context.field.value, [{ code: 'OLD', name: null, fields: [] }]);
    await missingCategory.sync.listeners.click();
    assert.deepEqual(JSON.parse(missingCategory.field.value), {
        OLD: { enabled: true, target: null, category: apiCategory, fields: [] },
    });
});

test('synchronization rejects malformed category objects without changing the configuration', async () => {
    const initial = '{"OLD":{"enabled":true,"target":null,"category":{"code":"product","name":"Product"}}}';
    const context = setup(initial, [{ code: 'OLD', name: null, category: { code: 123, name: 'Invalid' }, fields: [] }]);
    await context.sync.listeners.click();
    assert.equal(context.field.value, initial);
    assert.equal(context.error.textContent, 'API error');
});

test('synchronization does not invent a service name from its code', async () => {
    const context = setup('{}', [{ code: 'NEW_CODE', name: null, fields: [] }]);
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), {
        NEW_CODE: { enabled: true, target: null, fields: [] },
    });
});

test('repeated synchronization does not add duplicates or change targets', async () => {
    const context = setup('{"OLD":{"enabled":false,"target":"product.title"}}', [{ code: 'NEW', name: 'New service', fields: [] }]);
    await context.sync.listeners.click();
    await context.sync.listeners.click();
    assert.deepEqual(JSON.parse(context.field.value), {
        OLD: { enabled: false, target: 'product.title' },
        NEW: { enabled: true, target: null, name: 'New service', fields: [] },
    });
    assert.equal(context.success.textContent, 'Up to date');
    assert.equal(context.fetches(), 2);
});

test('synchronization reports when neither the catalog nor configuration has services', async () => {
    const context = setup('{}');
    await context.sync.listeners.click();
    assert.equal(context.field.value, '{}');
    assert.equal(context.success.textContent, 'No remote services');
});

for (const value of ['{invalid', '[]', '{"OLD":{"enabled":false}}', '{"OLD":{"enabled":"false","target":null}}']) {
    test(`synchronization rejects invalid services ${value}`, async () => {
        const context = setup(value, [{ code: 'NEW', name: 'New service', fields: [] }]);
        await context.sync.listeners.click();
        assert.equal(context.field.value, value);
        assert.equal(context.error.textContent, 'Invalid JSON');
        assert.equal(context.sync.disabled, false);
    });
}

test('synchronization preserves configuration when the API fails', async () => {
    const initial = '{"OLD":{"enabled":false,"target":"product.title"}}';
    const context = setup(initial, [], { ok: false, json: async () => ({}) });
    await context.sync.listeners.click();
    assert.equal(context.field.value, initial);
    assert.equal(context.error.textContent, 'API error');
    assert.equal(context.sync.disabled, false);
});

test('synchronization rejects incomplete service details without changing the JSON', async () => {
    const initial = '{"OLD":{"enabled":false,"target":"product.title"}}';
    const context = setup(initial, [{ code: 'NEW', name: 'New service' }]);
    await context.sync.listeners.click();
    assert.equal(context.field.value, initial);
    assert.equal(context.error.textContent, 'API error');
    assert.equal(context.sync.disabled, false);
});

test('the service picker shows service names and an update hint instead of codes', async () => {
    const modal = element({
        servicesUrl: '/services', serviceUrlTemplate: '/services/__service_code__',
        generationUrlTemplate: '/generate/__service_code__', servicePlaceholder: 'Select a service',
        channelPlaceholder: 'Select a channel', noConfiguration: 'No configuration', noServices: 'No services',
        fieldsMissing: 'Fields missing', apiError: 'API error', fieldsManual: 'Manual fields',
        valuesLabel: 'Values', invalidValues: 'Invalid values', generationError: 'Generation error',
        serviceNameMissing: 'Service name unavailable; update services',
    });
    const channelSelect = element();
    const serviceSelect = element();
    const channelWrapper = element();
    const fieldsContainer = element();
    const errorContainer = element();
    const resultContainer = element();
    const notification = element();
    notification.querySelector = () => element();
    const history = element();
    history.querySelector = () => element();
    const historyModal = element();
    historyModal.querySelector = () => element();
    const serviceNameWarning = element();
    const generateButton = element();
    const elements = {
        '[data-gutenbr-channel]': channelSelect,
        '[data-gutenbr-channel-wrapper]': channelWrapper,
        '[data-gutenbr-service]': serviceSelect,
        '[data-gutenbr-service-name-warning]': serviceNameWarning,
        '[data-gutenbr-fields]': fieldsContainer,
        '[data-gutenbr-error]': errorContainer,
        '[data-gutenbr-result]': resultContainer,
        '[data-gutenbr-generate]': generateButton,
    };
    modal.querySelector = (selector) => elements[selector];
    modal.id = 'modal';
    const document = { getElementById: (id) => ({
        modal,
        'modal-notification': notification,
        'modal-result': resultContainer,
        'modal-loading': element(),
        'modal-history': historyModal,
    })[id], querySelector: () => history };
    class FakeOption {
        constructor(text, value) { this.text = text; this.value = value; }
    }
    const fetch = async () => ({
        ok: true,
        json: async () => ({
            channels: [{ code: 'WEB', name: 'Web Store' }],
            hasUnnamedServices: true,
            services: [
                { code: 'DESCRIPTION_CODE', name: 'Description service' },
            ],
        }),
    });
    vm.runInNewContext(productScript, { document, fetch, window: { location: { origin: 'https://example.test' } }, URL, Option: FakeOption });

    await modal.listeners['show.bs.modal']();
    await new Promise((resolve) => setImmediate(resolve));

    assert.deepEqual(serviceSelect.options.map(({ text, value }) => ({ text, value })), [
        { text: 'Select a service', value: '' },
        { text: 'Description service', value: 'DESCRIPTION_CODE' },
    ]);
    assert.equal(serviceNameWarning.textContent, 'Service name unavailable; update services');
    assert.equal(serviceNameWarning.classList.classes.has('d-none'), false);
});

test('the service picker distinguishes enabled services without names from an empty service list', async () => {
    const modal = element({
        servicesUrl: '/services', serviceUrlTemplate: '/services/__service_code__',
        generationUrlTemplate: '/generate/__service_code__', servicePlaceholder: 'Select a service',
        channelPlaceholder: 'Select a channel', noConfiguration: 'No configuration', noServices: 'No services',
        fieldsMissing: 'Fields missing', apiError: 'API error', fieldsManual: 'Manual fields',
        valuesLabel: 'Values', invalidValues: 'Invalid values', generationError: 'Generation error',
        serviceNameMissing: 'Service name unavailable; update services',
    });
    const channelSelect = element();
    const serviceSelect = element();
    const channelWrapper = element();
    const fieldsContainer = element();
    const errorContainer = element();
    const resultContainer = element();
    const notification = element();
    notification.querySelector = () => element();
    const history = element();
    history.querySelector = () => element();
    const historyModal = element();
    historyModal.querySelector = () => element();
    const serviceNameWarning = element();
    const generateButton = element();
    const elements = {
        '[data-gutenbr-channel]': channelSelect,
        '[data-gutenbr-channel-wrapper]': channelWrapper,
        '[data-gutenbr-service]': serviceSelect,
        '[data-gutenbr-service-name-warning]': serviceNameWarning,
        '[data-gutenbr-fields]': fieldsContainer,
        '[data-gutenbr-error]': errorContainer,
        '[data-gutenbr-result]': resultContainer,
        '[data-gutenbr-generate]': generateButton,
    };
    modal.querySelector = (selector) => elements[selector];
    modal.id = 'modal';
    const document = { getElementById: (id) => ({
        modal,
        'modal-notification': notification,
        'modal-result': resultContainer,
        'modal-loading': element(),
        'modal-history': historyModal,
    })[id], querySelector: () => history };
    const fetch = async () => ({
        ok: true,
        json: async () => ({
            channels: [{ code: 'WEB', name: 'Web Store' }],
            hasUnnamedServices: true,
            services: [],
        }),
    });
    vm.runInNewContext(productScript, { document, fetch, window: { location: { origin: 'https://example.test' } }, URL, Option: class { constructor(text, value) { this.text = text; this.value = value; } } });

    await modal.listeners['show.bs.modal']();
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(serviceSelect.disabled, true);
    assert.equal(serviceSelect.options.length, 1);
    assert.equal(serviceNameWarning.textContent, 'Service name unavailable; update services');
    assert.equal(errorContainer.textContent, '');
});

test('image fields from an array use a file input and send the selected image as a data URL', async () => {
    const context = setupProductModal([
        { name: 'images' },
        { name: 'title', type: 'text' },
    ]);
    await context.loadInputs();

    const imageInput = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')
        .find((input) => input.dataset.gutenbrField === 'images');
    const titleInput = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')
        .find((input) => input.dataset.gutenbrField === 'title');
    assert.equal(imageInput.type, 'file');
    imageInput.files = [{ dataUrl: 'data:image/png;base64,aGVsbG8=' }];
    titleInput.value = 'A title';

    await context.generate();

    assert.deepEqual(context.requests, [{
        channel_code: 'WEB',
        fields: { images: 'data:image/png;base64,aGVsbG8=', title: 'A title' },
        request_key: '000102030405060708090a0b0c0d0e0f',
    }]);
});

test('image fields in properties are rendered as file inputs and omitted when no file is selected', async () => {
    const context = setupProductModal({
        properties: {
            upload: { type: 'file' },
            caption: { type: 'string' },
        },
    });
    await context.loadInputs();

    const inputs = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]');
    const fileInput = inputs.find((input) => input.dataset.gutenbrField === 'upload');
    const captionInput = inputs.find((input) => input.dataset.gutenbrField === 'caption');
    assert.equal(fileInput.type, 'file');
    captionInput.value = 'Caption';

    await context.generate();

    assert.deepEqual(context.requests, [{ channel_code: 'WEB', fields: { caption: 'Caption' }, request_key: '000102030405060708090a0b0c0d0e0f' }]);
});

test('a file read error is reported and prevents the generation request', async () => {
    const context = setupProductModal([{ name: 'image', type: 'image' }]);
    await context.loadInputs();
    const fileInput = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0];
    fileInput.files = [{ failToRead: true }];

    await context.generate();

    assert.deepEqual(context.requests, []);
    assert.equal(context.errorContainer.textContent, 'Generation error');
    assert.equal(context.loadingOverlay.classList.classes.has('d-none'), true);
    assert.equal(context.modal.hideCount, 0);
});

for (const [apiError, expectedMessage] of [
    ['generation_authentication_error', 'Check the API key'],
    ['generation_service_error', 'Update services'],
    ['generation_rate_limit', 'Wait before retrying'],
    ['generation_invalid_fields', 'Check required fields'],
    ['generation_api_error', 'Gutenbr API unavailable (HTTP 400)'],
]) {
    test(`generation shows a safe message for ${apiError}`, async () => {
        const response = { ok: false, json: async () => ({ error: apiError, status: 400, detail: 'private upstream response' }) };
        const context = setupProductModal([{ name: 'title' }], {}, { result: 'unused' }, response);
        await context.loadInputs();
        context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0].value = 'A title';

        await context.generate();

        assert.equal(context.requests.length, 1);
        assert.equal(context.notificationMessage.textContent, expectedMessage);
        assert.equal(context.notification.classList.classes.has('alert-danger'), true);
        assert.equal(context.errorContainer.textContent, '');
        assert.notEqual(context.notificationMessage.textContent, 'private upstream response');
        assert.equal(context.modal.hideCount, 1);
        assert.equal(context.loadingOverlay.classList.classes.has('d-none'), true);
    });
}

test('generation does not invent an HTTP status when the API error has none', async () => {
    const response = { ok: false, json: async () => ({ error: 'generation_api_error', status: 0 }) };
    const context = setupProductModal([{ name: 'title' }], {}, { result: 'unused' }, response);
    await context.loadInputs();
    context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0].value = 'A title';

    await context.generate();

    assert.equal(context.notificationMessage.textContent, 'Gutenbr API unavailable');
    assert.equal(context.modal.hideCount, 1);
});

test('the loading overlay blocks duplicate requests and premature modal closure until generation completes', async () => {
    let resolveResponse;
    const pendingResponse = new Promise((resolve) => { resolveResponse = resolve; });
    const context = setupProductModal([{ name: 'title' }], {}, { result: 'unused' }, pendingResponse);
    await context.loadInputs();
    context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0].value = 'A title';

    const generation = context.generate();
    await new Promise((resolve) => setImmediate(resolve));

    assert.equal(context.loadingOverlay.classList.classes.has('d-none'), false);
    assert.equal(context.loadingOverlay.classList.classes.has('d-flex'), true);
    assert.equal(context.loadingOverlay.getAttribute('aria-hidden'), 'false');
    assert.equal(context.generateButton.disabled, true);
    let prevented = false;
    context.modal.listeners['hide.bs.modal']({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);

    await context.generate();
    assert.equal(context.requests.length, 1);
    assert.equal(context.modal.hideCount, 0);

    resolveResponse({ ok: true, json: async () => ({ result: 'Generated copy' }) });
    await generation;

    assert.equal(context.loadingOverlay.classList.classes.has('d-none'), true);
    assert.equal(context.loadingOverlay.getAttribute('aria-hidden'), 'true');
    assert.equal(context.notificationMessage.textContent, 'Generation succeeded');
    assert.equal(context.resultContainer.textContent, '"Generated copy"');
    assert.equal(context.resultContainer.classList.classes.has('d-none'), false);
    assert.equal(context.modal.hideCount, 1);
});

test('required structured fields are marked and optional fields are not', async () => {
    const context = setupProductModal([
        { name: 'title', label: 'Product title', required: true },
        { name: 'subtitle', label: 'Subtitle', required: false },
    ]);
    await context.loadInputs();

    const wrappers = context.fieldsContainer.children;
    const requiredLabel = wrappers[0].children[0];
    const optionalLabel = wrappers[1].children[0];
    const requiredInput = wrappers[0].children[1];
    const optionalInput = wrappers[1].children[1];
    assert.equal(requiredInput.required, true);
    assert.equal(optionalInput.required, false);
    assert.equal(requiredLabel.children[0].textContent, ' *');
    assert.equal(requiredLabel.children[0].getAttribute('aria-hidden'), 'true');
    assert.equal(optionalLabel.children.length, 0);
});

test('the notification can be dismissed without removing the result and reappears after another generation', async () => {
    const context = setupProductModal([{ name: 'title' }]);
    await context.loadInputs();
    context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')[0].value = 'A title';

    await context.generate();
    const firstResult = context.resultContainer.textContent;
    assert.equal(context.notification.classList.classes.has('d-none'), false);

    context.dismissNotification.listeners.click();
    assert.equal(context.notification.classList.classes.has('d-none'), true);
    assert.equal(context.resultContainer.textContent, firstResult);
    assert.equal(context.resultContainer.classList.classes.has('d-none'), false);

    await context.generate();
    assert.equal(context.requests.length, 2);
    assert.equal(context.notification.classList.classes.has('d-none'), false);
    assert.equal(context.notificationMessage.textContent, 'Generation succeeded');
});

for (const [definitionType, definitions] of [
    ['array', [{ name: 'destination', label: 'Target', description: 'Choose a writing target', required: true }, { name: 'title', type: 'text' }]],
    ['properties', { properties: { destination: { label: 'Target', description: 'Choose a writing target', required: true }, title: { type: 'text' } } }],
]) {
    for (const destination of ['Produit', 'Catégorie']) {
        test(`destination radios from ${definitionType} send ${destination} and preserve neighboring fields`, async () => {
            const context = setupProductModal(definitions);
            await context.loadInputs();

            const inputs = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]');
            const radios = inputs.filter((input) => input.dataset.gutenbrField === 'destination');
            const title = inputs.find((input) => input.dataset.gutenbrField === 'title');
            assert.deepEqual(radios.map((radio) => [radio.type, radio.value]), [
                ['radio', 'Produit'], ['radio', 'Catégorie'],
            ]);
            const wrapper = context.fieldsContainer.children.find((child) => child.children.some((node) => node.tagName === 'FIELDSET'));
            const fieldset = wrapper.children.find((node) => node.tagName === 'FIELDSET');
            assert.equal(fieldset.children[0].tagName, 'LEGEND');
            assert.equal(fieldset.children[0].textContent, 'Target');
            assert.equal(fieldset.children[0].children[0].textContent, ' *');
            assert.equal(radios[0].required, true);
            assert.deepEqual(fieldset.children.slice(1).map((radioWrapper) => radioWrapper.children[1].textContent), ['Product', 'Category']);
            assert.equal(wrapper.children.find((node) => node.className === 'form-text').textContent, 'Choose a writing target');
            radios.find((radio) => radio.value === destination).checked = true;
            title.value = 'A title';

            await context.generate();

            assert.deepEqual(context.requests, [{
                channel_code: 'WEB',
                fields: { destination, title: 'A title' },
                request_key: '000102030405060708090a0b0c0d0e0f',
            }]);
        });
    }
}

test('generation is blocked when the required destination radio is not selected', async () => {
    const context = setupProductModal([{ name: 'destination', required: true }]);
    await context.loadInputs();

    await context.generate();

    assert.deepEqual(context.requests, []);
    assert.equal(context.errorContainer.textContent, 'Choose Product or Category');
});

test('an optional destination radio is omitted when no option is selected', async () => {
    const context = setupProductModal([{ name: 'destination' }, { name: 'title' }]);
    await context.loadInputs();
    context.fieldsContainer.querySelectorAll('[data-gutenbr-field]')
        .find((input) => input.dataset.gutenbrField === 'title').value = 'A title';

    await context.generate();

    assert.deepEqual(context.requests, [{ channel_code: 'WEB', fields: { title: 'A title' }, request_key: '000102030405060708090a0b0c0d0e0f' }]);
});

test('language uses configured locales and sends the chosen Gutenbr code and Sylius locale', async () => {
    const context = setupProductModal([{ name: 'lang' }, { name: 'title' }], { fr_FR: 'FR', fr_BE: 'FR', en_US: 'EN' });
    await context.loadInputs();
    const inputs = context.fieldsContainer.querySelectorAll('[data-gutenbr-field]');
    const language = inputs.find((input) => input.dataset.gutenbrField === 'lang');
    assert.equal(language.tagName, 'SELECT');
    assert.deepEqual(language.options.map(({ text, value }) => [text, value]), [
        ['Select a language', ''], ['fr_FR (FR)', 'fr_FR'], ['fr_BE (FR)', 'fr_BE'], ['en_US (EN)', 'en_US'],
    ]);
    language.value = 'fr_BE';
    inputs.find((input) => input.dataset.gutenbrField === 'title').value = 'Title';

    await context.generate();

    assert.deepEqual(context.requests, [{ channel_code: 'WEB', locale: 'fr_BE', fields: { lang: 'FR', title: 'Title' }, request_key: '000102030405060708090a0b0c0d0e0f' }]);
});

test('generation is blocked when the language is not selected or no locale is configured', async () => {
    for (const localeMap of [{ fr_FR: 'FR' }, {}]) {
        const context = setupProductModal([{ name: 'language' }], localeMap);
        await context.loadInputs();
        await context.generate();
        assert.deepEqual(context.requests, []);
        assert.equal(context.errorContainer.textContent, Object.keys(localeMap).length ? 'Select a language' : 'Configure languages');
    }
});

test('a persistence failure shows the result with a warning', async () => {
    const context = setupProductModal([{ name: 'title' }], {}, { result: 'Generated copy', persistence_error: true });
    await context.loadInputs();
    await context.generate();

    assert.equal(context.resultContainer.textContent, '"Generated copy"');
    assert.equal(context.notificationMessage.textContent, 'Save failed; copy result');
    assert.equal(context.notification.classList.classes.has('alert-warning'), true);
    assert.equal(context.resultContainer.classList.classes.has('d-none'), false);
    assert.equal(context.modal.hideCount, 1);
});