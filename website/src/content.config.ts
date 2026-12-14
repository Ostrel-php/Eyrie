import { docsSchema } from '@astrojs/starlight/schema';
import { glob } from 'astro/loaders';
import { z } from 'astro/zod';
import { defineCollection } from 'astro:content';

export const collections = {
    docs: defineCollection({
        loader: glob({
            base: '../docs',
            // Design documents and READMEs stay on GitHub
            pattern: ['**/*.md', '!adr/**', '!architecture.md', '!roadmap.md', '!benchmark.md', '!**/README.md'],
        }),
        schema: docsSchema({
            extend: z.object({
                // Git blob hash of the English page, on translations
                source_blob: z.string().optional(),
            }),
        }),
    }),
};
