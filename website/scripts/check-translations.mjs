import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Reports the translations whose source_blob no longer matches their English page.
 *
 * Warns without failing: a translation may follow its English page in a later pull request.
 * On GitHub Actions, each problem is also printed as a warning annotation.
 */
const root = fileURLToPath(new URL('../../', import.meta.url));
const locales = ['fr', 'es', 'it', 'de', 'pt-br'];
const annotate = 'true' === process.env.GITHUB_ACTIONS;

// Same hash as `git hash-object`: this repository uses the SHA-256 object format, and LF line endings (.gitattributes)
const blob = (content) => createHash('sha256')
    .update(`blob ${content.length}\0`)
    .update(content)
    .digest('hex')
    .slice(0, 12);

const declared = (text) => text.match(/^<!-- source_blob: ([0-9a-f]+) -->/)?.[1]
    ?? text.match(/^---\n(?:.*\n)*?source_blob: "?([0-9a-f]+)"?\n(?:.*\n)*?---\n/)?.[1]
    ?? null;

const warnings = [];
let count = 0;

for (const locale of locales) {
    const directory = join(root, 'docs', locale);
    const pages = readdirSync(directory, { recursive: true }).filter((file) => file.endsWith('.md')).sort();

    for (const page of pages) {
        const translation = join(directory, page);
        const source = 'README.md' === page ? join(root, 'README.md') : join(root, 'docs', page);
        const file = relative(root, translation);
        const expected = declared(readFileSync(translation, 'utf8'));
        ++count;

        if (!existsSync(source)) {
            warnings.push([file, `no English page ${relative(root, source)}`]);
        } else if (null === expected) {
            warnings.push([file, 'no source_blob declared']);
        } else if (expected !== blob(readFileSync(source))) {
            warnings.push([file, `outdated: ${relative(root, source)} changed since source_blob ${expected}`]);
        }
    }
}

for (const [file, message] of warnings) {
    console.log(annotate ? `::warning file=${file},title=Translation::${message}` : `${file}: ${message}`);
}
console.log(`${count} translations checked, ${warnings.length} to update.`);
