const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const templates = [
    'gutenbr_config/index.html.twig',
    'gutenbr_config/form.html.twig',
    'gutenbr_generation/index.html.twig',
    'gutenbr_generation/show.html.twig',
];
const stickyHeaderScript = readFileSync(path.join(
    __dirname,
    '../../vendor/sylius/sylius/src/Sylius/Bundle/AdminBundle/Resources/assets/scripts/sticky-header.js',
), 'utf8');

test('Gutenbr admin page headers use the Sylius sticky observer', () => {
    for (const templatePath of templates) {
        const template = readFileSync(path.join(__dirname, '../../templates/admin', templatePath), 'utf8');
        const headers = template.match(/<div class="page-header d-print-none"[^>]*>/g) ?? [];

        assert.equal(headers.length, 1, `${templatePath} should have one page header`);
        assert.match(headers[0], /\sdata-sticky-header(?:\s|>)/, `${templatePath} should opt in to Sylius sticky behavior`);

        const classes = new Set();
        let observeTarget = null;
        let intersectionCallback = null;
        let observedOptions = null;
        const header = {
            classList: {
                toggle(name, force) {
                    if (force) classes.add(name);
                    else classes.delete(name);
                },
            },
        };

        vm.runInNewContext(stickyHeaderScript, {
            document: { querySelector: (selector) => selector === '[data-sticky-header]' ? header : null },
            IntersectionObserver: class {
                constructor(callback, options) {
                    intersectionCallback = callback;
                    observedOptions = options;
                }

                observe(target) {
                    observeTarget = target;
                }
            },
        });

        assert.equal(observeTarget, header, `${templatePath} header should be observed`);
        assert.equal(observedOptions.threshold.length, 1);
        assert.equal(observedOptions.threshold[0], 1);

        intersectionCallback([{ target: header, intersectionRatio: 0.99 }]);
        assert.equal(classes.has('is-sticky'), true, `${templatePath} should become sticky while scrolled`);

        intersectionCallback([{ target: header, intersectionRatio: 1 }]);
        assert.equal(classes.has('is-sticky'), false, `${templatePath} should clear sticky state at the top`);
    }
});