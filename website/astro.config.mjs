import { satteri } from '@astrojs/markdown-satteri';
import starlight from '@astrojs/starlight';
import { defineConfig } from 'astro/config';
import checkLinks from './plugins/check-links.mjs';
import markdownLinks from './plugins/markdown-links.mjs';

const repository = 'https://github.com/Ostrel-php/Eyrie';

// Same setup as the Ostrel documentation site
export default defineConfig({
    site: 'https://ostrel-php.github.io',
    base: '/Eyrie',
    trailingSlash: 'always',
    markdown: {
        processor: satteri({ hastPlugins: [markdownLinks({ repository })] }),
    },
    integrations: [
        starlight({
            title: 'Eyrie',
            description: 'LINQ-style ORM for PHP, where queries are closures translated to SQL.',
            logo: {
                light: '../docs/assets/logo.svg',
                dark: '../docs/assets/logo-dark.svg',
                replacesTitle: true,
            },
            favicon: '/favicon.svg',
            customCss: ['./src/styles/eyrie.css'],
            // Asides and heading links are only applied to these pages
            markdown: { processedDirs: ['../docs'] },
            social: [{ icon: 'github', label: 'GitHub', href: repository }],
            // The pages are in docs/, next to this project
            editLink: { baseUrl: `${repository}/edit/main/website/` },
            defaultLocale: 'root',
            // English at the root of docs/, one directory per translation
            locales: {
                root: { label: 'English', lang: 'en' },
                fr: { label: 'Français', lang: 'fr' },
                es: { label: 'Español', lang: 'es' },
                it: { label: 'Italiano', lang: 'it' },
                de: { label: 'Deutsch', lang: 'de' },
                'pt-br': { label: 'Português (Brasil)', lang: 'pt-BR' },
            },
            sidebar: [
                {
                    label: 'Start here',
                    translations: { fr: 'Pour commencer', es: 'Para empezar', it: 'Per iniziare', de: 'Erste Schritte', 'pt-BR': 'Comece aqui' },
                    items: ['getting-started', 'guides/concepts'],
                },
                {
                    label: 'Guides',
                    translations: { fr: 'Guides', es: 'Guías', it: 'Guide', de: 'Anleitungen', 'pt-BR': 'Guias' },
                    items: ['guides/queries', 'guides/translation', 'guides/relations', 'guides/writes', 'guides/soft-delete-and-tenants', 'guides/types', 'guides/migrations', 'guides/database', 'guides/runtimes', 'guides/testing', 'guides/mysql', 'guides/sqlite', 'guides/documents', 'guides/code-tools', 'guides/doctrine', 'guides/eyrie-vs-doctrine', 'guides/errors', 'guides/configuration', 'guides/upgrading'],
                },
                {
                    label: 'API reference',
                    translations: { fr: 'Référence de l’API', es: 'Referencia de la API', it: 'Riferimento API', de: 'API-Referenz', 'pt-BR': 'Referência da API' },
                    items: ['api', 'api/database', 'api/query', 'api/groups', 'api/page', 'api/finds-entities', 'api/tracker', 'api/extension', 'api/migrations', 'api/mapping', 'api/documents', 'api/exceptions', 'api/bridges'],
                },
                {
                    label: 'Integrations',
                    translations: { fr: 'Intégrations', es: 'Integraciones', it: 'Integrazioni', de: 'Integrationen', 'pt-BR': 'Integrações' },
                    items: ['guides/symfony', 'guides/laravel', 'guides/ostrel'],
                },
            ],
        }),
        checkLinks(),
    ],
});
