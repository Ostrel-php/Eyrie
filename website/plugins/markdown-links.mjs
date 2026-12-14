import { existsSync } from 'node:fs';
import { dirname, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const docs = resolve(root, 'docs');
const designDocuments = /^(adr\/|architecture\.md$|roadmap\.md$|benchmark\.md$|(.*\/)?README\.md$)/;
const locale = /^(fr|es|it|de|pt-br)\//;

/**
 * Converts the relative links to files, which work on GitHub:
 *
 * - to the address of the page. It is relative too, so that an English page
 *   shown in place of a missing translation links to the same language;
 * - or to GitHub, for files that are not pages of the site.
 */
export default function markdownLinks({ repository }) {
    return {
        name: 'eyrie:markdown-links',
        element: {
            filter: ['a'],
            visit(node, context) {
                const href = node.properties?.href;
                // Addresses, absolute paths and anchors are kept
                if ('string' !== typeof href || /^([a-z][a-z0-9+.-]*:|\/|#)/i.test(href)) {
                    return;
                }

                context.setProperty(node, 'href', convert(href, fileURLToPath(context.fileURL), repository));
            },
        },
    };
}

function convert(href, source, repository) {
    const [path, anchor] = href.split('#', 2);
    const target = resolve(dirname(source), decodeURI(path));
    const page = relative(docs, target).split(sep).join('/');
    const hash = anchor ? `#${anchor}` : '';

    // A page not translated yet is shown in English
    if (!existsSync(target) && !existsSync(resolve(docs, page.replace(locale, '')))) {
        throw new Error(`Broken link to "${href}" in ${relative(root, source)}.`);
    }

    if (page.startsWith('..') || !page.endsWith('.md') || designDocuments.test(page)) {
        return `${repository}/blob/main/${relative(root, target).split(sep).join('/')}${hash}`;
    }

    return `${relative(address(relative(docs, source)), address(page)).split(sep).join('/') || '.'}/${hash}`;
}

/** The address of a page, from the root of the site. */
function address(page) {
    return `/${page.split(sep).join('/').replace(/(^|\/)index\.md$/, '').replace(/\.md$/, '')}`;
}
