import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Fails the build when a link of the site leads to a missing page, file or heading.
 */
export default function checkLinks() {
    let config;

    return {
        name: 'eyrie:check-links',
        hooks: {
            'astro:config:done': (options) => {
                config = options.config;
            },
            'astro:build:done': ({ dir, logger }) => {
                const output = fileURLToPath(dir);
                const base = config.base.replace(/\/?$/, '/');
                const pages = new Map(readdirSync(output, { recursive: true })
                    .filter((file) => file.endsWith('.html'))
                    .map((file) => [file, readFileSync(join(output, file), 'utf8')]));
                const errors = new Set();
                let count = 0;

                for (const [file, html] of pages) {
                    const address = new URL(base + file.replace(/index\.html$/, ''), config.site);
                    for (const [, href] of html.matchAll(/<a\s[^>]*?href="([^"]*)"/g)) {
                        const url = new URL(href.replaceAll('&amp;', '&'), address);
                        if (url.origin !== address.origin) {
                            continue;
                        }

                        ++count;
                        const path = decodeURI(url.pathname);
                        const target = path.startsWith(base) ? path.slice(base.length).replace(/(^|\/)$/, '$1index.html') : null;
                        const id = decodeURIComponent(url.hash.slice(1));
                        if (null === target || !existsSync(join(output, target))) {
                            errors.add(`${file}: "${href}" leads to a missing page`);
                        } else if ('' !== id && '_top' !== id && pages.has(target) && !pages.get(target).includes(`id="${id}"`)) {
                            errors.add(`${file}: "${href}" leads to a missing heading`);
                        }
                    }
                }

                if (errors.size > 0) {
                    throw new Error(`Broken links:\n${[...errors].join('\n')}`);
                }
                logger.info(`${count} links checked.`);
            },
        },
    };
}
