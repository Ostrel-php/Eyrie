# Eyrie Flex recipe

Sources of the [Symfony Flex](https://symfony.com/doc/current/setup/flex.html) recipe of Eyrie ([ADR 0013](../docs/adr/0013-integrations.md)), in the layout of a recipe repository: `<vendor>/<package>/<minimum version>/`.

The recipe:

- registers `Eyrie\Bridge\Symfony\EyrieBundle` for all environments;
- creates `config/packages/eyrie.yaml`, with the other options commented out with their default value;
- shows in `.env` how to define `DATABASE_URL`, as a comment: an active value would replace the one of another package, such as DoctrineBundle.

Eyrie is under MPL-2.0, which the contributed recipes repository does not accept. The recipe is published, compiled, in the [Ostrel-php/eyrie-recipes](https://github.com/Ostrel-php/eyrie-recipes) repository.

Update the recipe when an option is added or a default changes: `RecipeTest` checks both. Then compile it with `make recipe`, and copy the content of `var/recipes/` into the recipe repository. A new version directory is only needed when a change does not apply to the versions already covered.
