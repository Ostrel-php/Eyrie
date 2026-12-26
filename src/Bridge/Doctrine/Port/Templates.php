<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Bridge\Doctrine\Port;

use Doctrine\Common\Collections\ReadableCollection;
use PhpParser\Node\Stmt;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\BlockReferenceExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\MacroReferenceExpression;
use Twig\Node\Expression\MethodCallExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\ForNode;
use Twig\Node\ImportNode;
use Twig\Node\IncludeNode;
use Twig\Node\MacroNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\SetNode;
use Twig\Node\WithNode;
use Twig\Source as TwigSource;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Follows the entities given to the templates of Twig: the relations that a template reads are read by the code that renders
 * it.
 *
 * @internal
 */
final class Templates
{
    /** The filters that give one of the elements, or some of them. */
    private const array ONE = ['first', 'last', 'random'];
    private const array SAME = ['slice', 'sort', 'reverse', 'filter', 'default', 'merge', 'batch', 'raw', 'shuffle', 'find'];

    /** What a Collection of Doctrine has, and an array does not. */
    private const array ON_COLLECTION = [
        'empty' => '%s is empty', 'isempty' => '%s is empty', 'count' => '%s|length', 'first' => '%s|first', 'last' => '%s|last',
        'toarray' => '%s', 'values' => '%s', 'getvalues' => '%s', 'keys' => '%s|keys', 'getkeys' => '%s|keys',
    ];

    /** @var array<string, string> the paths by name */
    private array $files = [];
    /** @var array<string, ModuleNode|null> */
    private array $modules = [];
    /** @var array<string, array<int, list<array{string, string, string}>>> what to replace, by path and line, with the method that it called */
    public array $edits = [];
    /** @var array<string, array<int, array<string, true>>> what is left to the developer, by path and line */
    public array $todos = [];
    /** @var array<string, string> the templates that cannot be read, with the reason */
    public array $errors = [];
    /** @var array<string, true> the ones being read */
    private array $reading = [];
    private Flow $flow;
    private ?Environment $twig = null;

    /** @param list<string> $directories */
    public function __construct(private readonly Project $project, array $directories)
    {
        foreach ($directories as $directory) {
            $files = is_dir($directory) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) : [];
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && 'twig' === $file->getExtension()) {
                    $this->files[strtr(substr($file->getPathname(), \strlen($directory) + 1), '\\', '/')] ??= $file->getPathname();
                }
            }
        }
        ksort($this->files);
    }

    public function follow(Flow $flow): void
    {
        $this->flow = $flow;
    }

    /**
     * Reads the templates that some code renders.
     *
     * @param list<string>         $names   a name, or a pattern such as `blog/index.*.twig`
     * @param array<string, Value> $context
     */
    public function render(array $names, array $context): void
    {
        foreach ($names as $name) {
            foreach (isset($this->files[$name]) ? [$name] : array_filter(array_keys($this->files), static fn (string $file) => str_contains($name, '*') && fnmatch($name, $file)) as $file) {
                $this->template($file, $context);
            }
        }
    }

    /** Reads the templates of the components of Symfony UX, whose methods load what they show. */
    public function components(): void
    {
        foreach ($this->project->classes as $name => $class) {
            $template = $this->componentOf($class)[1] ?? null;
            if (null !== $template) {
                $this->flow->from($name, $class, fn () => $this->render([$template], ["\0this" => new Value(keys: [$name => new Value()])]));
            }
        }
    }

    private static function templateOf(string $component): string
    {
        return 'components/'.strtr($component, ':', '/').'.html.twig';
    }

    /** @return array{string, string}|null the name of a component, and its template */
    private function componentOf(Stmt\ClassLike $class): ?array
    {
        foreach (array_merge(...array_map(static fn ($group) => $group->attrs, $class->attrGroups)) as $attribute) {
            if (!\in_array($attribute->name->getLast(), ['AsLiveComponent', 'AsTwigComponent'], true)) {
                continue;
            }
            $name = $class->name?->toString() ?? '';
            $template = null;
            foreach ($attribute->args as $i => $arg) {
                $text = $arg->value instanceof \PhpParser\Node\Scalar\String_ ? $arg->value->value : null;
                if (null !== $text && 'template' === ($arg->name?->toString() ?? [1 => 'template'][$i] ?? '')) {
                    $template = $text;
                }
                $name = null !== $text && 'name' === ($arg->name?->toString() ?? [0 => 'name'][$i] ?? '') ? $text : $name;
            }

            return [$name, $template ?? self::templateOf($name)];
        }

        return null;
    }

    /**
     * @param array<string, Value> $context
     * @param array<string, true>  $replaced the blocks that a template that extends this one defines
     */
    private function template(string $name, array $context, array $replaced = []): void
    {
        $module = $this->module($name);
        $key = $name.' '.implode(' ', array_map(self::signature(...), array_keys($context), $context));
        if (null === $module || isset($this->reading[$key]) || 30 < \count($this->reading)) {
            return;
        }
        $this->reading[$key] = true;
        $this->read($module, $name, $context, $replaced);
        unset($this->reading[$key]);
    }

    private static function signature(string $variable, Value $value): string
    {
        return $variable.':'.implode(',', array_map(static fn (Path $path) => $path->key(), [...$value->paths, ...$value->items]));
    }

    /**
     * @param array<string, Value> $context
     * @param array<string, true>  $replaced
     */
    private function read(ModuleNode $module, string $name, array $context, array $replaced): void
    {
        $scope = new Scope($module, $name);
        $this->visit($module->getNode('body'), $context, $scope);
        foreach ($module->getNode('blocks') as $block => $node) {
            if (!isset($scope->blocks[$block]) && !isset($replaced[$block])) {
                $this->block((string) $block, $node, $context, $scope);
            }
        }
        if ($module->hasNode('parent')) {
            $blocks = array_fill_keys(array_map(strval(...), array_keys(iterator_to_array($module->getNode('blocks')))), true);
            foreach ($this->names($module->getNode('parent')) as $parent) {
                $this->template($parent, $context, $scope->isParentRead ? $replaced : $blocks + $replaced);
            }
        }
    }

    /** @param array<string, Value> $context */
    private function block(string $name, Node $node, array $context, Scope $scope): void
    {
        $scope->blocks[$name] = true;
        foreach ($node instanceof BlockNode ? [$node] : $node as $block) {
            if ($block instanceof BlockNode) {
                $this->visit($block->getNode('body'), $context, $scope);
            }
        }
    }

    private function module(string $name): ?ModuleNode
    {
        if (\array_key_exists($name, $this->modules)) {
            return $this->modules[$name];
        }
        $path = $this->files[$name] ?? null;
        if (null === $path) {
            return $this->modules[$name] = null;
        }
        try {
            $code = (string) file_get_contents($path);
            $lexer = 'Symfony\UX\TwigComponent\Twig\TwigPreLexer';
            if (class_exists($lexer)) {
                $code = new \ReflectionMethod($lexer, 'preLexComponents')->invoke(\is_object($object = new $lexer()) ? $object : null, $code); // <twig:Component>
            }

            return $this->modules[$name] = $this->twig()->parse($this->twig()->tokenize(new TwigSource(\is_string($code) ? $code : '', $name, $path)));
        } catch (SyntaxError $e) {
            $this->errors[$path] = $e->getRawMessage();

            return $this->modules[$name] = null;
        }
    }

    /** Twig, without the functions of the application: only their names are read. */
    private function twig(): Environment
    {
        if (null !== $this->twig) {
            return $this->twig;
        }
        $twig = new Environment(new ArrayLoader());
        $nothing = static fn (mixed ...$arguments): string => '';
        $twig->registerUndefinedFunctionCallback(static fn (string $name) => new TwigFunction($name, $nothing, ['is_variadic' => true]));
        $twig->registerUndefinedFilterCallback(static fn (string $name) => new TwigFilter($name, $nothing, ['is_variadic' => true]));
        $twig->registerUndefinedTestCallback(static fn (string $name) => new TwigTest($name, $nothing, ['is_variadic' => true]));
        $twig->registerUndefinedTokenParserCallback(static fn (string $name) => new TagParser($name));

        return $this->twig = $twig;
    }

    /** @return list<string> the names of the templates that an expression can give */
    private function names(Node $expr): array
    {
        if ($expr instanceof ConstantExpression) {
            return \is_string($expr->getAttribute('value')) ? [$expr->getAttribute('value')] : [];
        }
        if ($expr instanceof NameExpression) {
            return [];
        }

        return array_merge(...array_values(array_map($this->names(...), iterator_to_array($expr))));
    }

    /** @param array<string, Value> $context */
    private function visit(Node $node, array &$context, Scope $scope): Value
    {
        return match (true) {
            $node instanceof ForNode => $this->loop($node, $context, $scope),
            $node instanceof SetNode => $this->set($node, $context, $scope),
            $node instanceof EmbedNode => $this->embed($node, $context, $scope),
            $node instanceof IncludeNode => $this->include($this->names($node->getNode('expr')), $node->hasNode('variables') ? $this->visit($node->getNode('variables'), $context, $scope) : new Value(), true === $node->getAttribute('only') ? $this->shared($context) : $context),
            $node instanceof WithNode => $this->with($node, $context, $scope),
            $node instanceof BlockReferenceNode => $this->reference($node->getAttribute('name'), $context, $scope),
            $node instanceof ImportNode => $this->import($node, $scope),
            $node instanceof NameExpression => $context[$this->text($node->getAttribute('name'))] ?? new Value(),
            $node instanceof GetAttrExpression => $this->attribute($node, $context, $scope),
            $node instanceof FunctionExpression => $this->function($node, $context, $scope),
            $node instanceof FilterExpression => $this->filter($node, $context, $scope),
            $node instanceof ArrayExpression => $this->list($node, $context, $scope),
            $node instanceof MacroReferenceExpression, $node instanceof MethodCallExpression => $this->macro($node, $context, $scope),
            $node instanceof BlockReferenceExpression => $this->called($node, $context, $scope),
            $node instanceof MacroNode, $node instanceof ArrowFunctionExpression => new Value(),
            default => $this->children($node, $context, $scope),
        };
    }

    private function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string, Value> $context */
    private function children(Node $node, array &$context, Scope $scope): Value
    {
        $scope->isParentRead = $scope->isParentRead || $node instanceof \Twig\Node\Expression\ParentExpression;
        $values = [new Value()];
        foreach ($node as $child) {
            $values[] = $this->visit($child, $context, $scope);
        }

        return Value::union(...$values);
    }

    /** @param array<string, Value> $context */
    private function loop(ForNode $node, array &$context, Scope $scope): Value
    {
        $list = $this->visit($node->getNode('seq'), $context, $scope);
        $own = $context;
        $own[$this->text($node->getNode('value_target')->getAttribute('name'))] = $list->item();
        $this->visit($node->getNode('body'), $own, $scope);
        if ($node->hasNode('else')) {
            $this->visit($node->getNode('else'), $context, $scope);
        }

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function set(SetNode $node, array &$context, Scope $scope): Value
    {
        $values = $node->getNode('values');
        $all = array_values(iterator_to_array($values));
        foreach (array_values(iterator_to_array($node->getNode('names'))) as $i => $name) {
            $value = $this->visit(true === $node->getAttribute('capture') || !isset($all[$i]) ? $values : $all[$i], $context, $scope);
            $variable = $this->text($name->getAttribute('name'));
            $context[$variable] = isset($context[$variable]) ? Value::union($context[$variable], $value) : $value;
        }

        return new Value();
    }

    /**
     * What a template receives when it does not receive the variables around it.
     *
     * @param array<string, Value> $context
     *
     * @return array<string, Value>
     */
    private function shared(array $context): array
    {
        return array_intersect_key($context, ['app' => true]);
    }

    /**
     * @param list<string>         $names
     * @param array<string, Value> $context
     */
    private function include(array $names, Value $variables, array $context): Value
    {
        $this->render($names, $variables->keys + $context);

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function embed(EmbedNode $node, array &$context, Scope $scope): Value
    {
        $variables = $node->hasNode('variables') ? $this->visit($node->getNode('variables'), $context, $scope) : new Value();
        $templates = $scope->module->hasAttribute('embedded_templates') ? $scope->module->getAttribute('embedded_templates') : [];
        foreach (is_iterable($templates) ? $templates : [] as $module) {
            if ($module instanceof ModuleNode && $module->getAttribute('index') === $node->getAttribute('index')) {
                $this->read($module, $scope->name, $variables->keys + (true === $node->getAttribute('only') ? $this->shared($context) : $context), []);
            }
        }

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function with(WithNode $node, array &$context, Scope $scope): Value
    {
        $variables = $node->hasNode('variables') ? $this->visit($node->getNode('variables'), $context, $scope) : new Value();
        $own = $variables->keys + (true === $node->getAttribute('only') ? $this->shared($context) : $context);
        $this->visit($node->getNode('body'), $own, $scope);

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function reference(mixed $name, array $context, Scope $scope): Value
    {
        $name = $this->text($name);
        if ($scope->module->getNode('blocks')->hasNode($name)) {
            $this->block($name, $scope->module->getNode('blocks')->getNode($name), $context, $scope);
        }

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function called(BlockReferenceExpression $node, array &$context, Scope $scope): Value
    {
        foreach ($this->names($node->getNode('name')) as $name) {
            if (!isset($scope->called[$name])) {
                $scope->called[$name] = true;
                $this->reference($name, $context, $scope);
                unset($scope->called[$name]);
            }
        }

        return new Value();
    }

    private function import(ImportNode $node, Scope $scope): Value
    {
        $variable = $node->getNode('var');
        $names = $node->getNode('expr') instanceof NameExpression ? [$scope->name] : $this->names($node->getNode('expr'));
        for ($name = $variable; $name->hasNode('var'); $name = $name->getNode('var')) {
        }
        $scope->imports[$this->text($name->getAttribute('name'))] = $names[0] ?? '';

        return new Value();
    }

    /** @param array<string, Value> $context */
    private function macro(Node $node, array &$context, Scope $scope): Value
    {
        $arguments = $this->visit($node->getNode('arguments'), $context, $scope);
        $template = $node->hasNode('template') ? $node->getNode('template') : $node->getNode('node');
        $variable = $template->hasAttribute('name') ? $this->text($template->getAttribute('name')) : '';
        $module = '_self' === $variable ? $scope->module : $this->module($scope->imports[$variable] ?? '');
        $name = (string) preg_replace('/^macro_/', '', $this->text($node->hasAttribute('name') ? $node->getAttribute('name') : $node->getAttribute('method')));
        $macros = null !== $module && $module->hasNode('macros') ? $module->getNode('macros') : null;
        $macro = null !== $macros && $macros->hasNode($name) ? $macros->getNode($name) : null;
        if (null === $macro || isset($scope->called['macro '.$name])) {
            return new Value();
        }
        $own = new Scope($module, '_self' === $variable ? $scope->name : $scope->imports[$variable]);
        $own->called = $scope->called + ['macro '.$name => true];
        $own->imports = $scope->imports;
        $variables = $this->shared($context);
        foreach ($this->parameters($macro->getNode('arguments')) as $i => $parameter) {
            $variables[$parameter] = $arguments->keys[$parameter] ?? array_values($arguments->keys)[$i] ?? new Value();
        }
        $this->visit($macro->getNode('body'), $variables, $own);

        return new Value();
    }

    /** @return list<string> the names of the parameters of a macro */
    private function parameters(Node $arguments): array
    {
        $names = [];
        foreach ($arguments as $key => $argument) {
            if ($arguments instanceof ArrayExpression) {
                if ($argument->hasAttribute('name')) {
                    $names[] = $this->text($argument->getAttribute('name'));
                }
            } else {
                $names[] = (string) $key;
            }
        }

        return $names;
    }

    /** @param array<string, Value> $context */
    private function list(ArrayExpression $node, array &$context, Scope $scope): Value
    {
        $items = $keys = [];
        /** @var array<array{key: Node, value: Node}> $pairs */
        $pairs = $node->getKeyValuePairs();
        foreach ($pairs as ['key' => $key, 'value' => $expr]) {
            $value = $this->visit($expr, $context, $scope);
            array_push($items, ...$value->paths);
            if ($key->hasAttribute('value') || $key->hasAttribute('name')) {
                $keys[$this->text($key->hasAttribute('value') ? $key->getAttribute('value') : $key->getAttribute('name'))] = $value;
            }
        }

        return new Value([], Value::unique($items), $keys);
    }

    /**
     * The arguments of a function, by position and by name.
     *
     * @param array<string, Value> $context
     *
     * @return array<array-key, Value>
     */
    private function arguments(Node $node, array &$context, Scope $scope): array
    {
        $values = [];
        foreach ($node->hasNode('arguments') ? $node->getNode('arguments') : [] as $key => $argument) {
            if (!$argument instanceof ArrowFunctionExpression) {
                $values[$key] = $this->visit($argument, $context, $scope);
            }
        }

        return $values;
    }

    /** @param array<string, Value> $context */
    private function function(FunctionExpression $node, array &$context, Scope $scope): Value
    {
        $name = $this->text($node->getAttribute('name'));
        $values = $this->arguments($node, $context, $scope);
        $arguments = $node->getNode('arguments');
        $first = $arguments->hasNode('0') ? $arguments->getNode('0') : null;
        $given = $values[1] ?? $values['variables'] ?? $values['props'] ?? $values['attributes'] ?? new Value();
        if ('include' === $name) {
            $flag = $arguments->hasNode('with_context') ? $arguments->getNode('with_context') : ($arguments->hasNode('2') ? $arguments->getNode('2') : null);
            $isAlone = $flag instanceof ConstantExpression && false === $flag->getAttribute('value');

            return $this->include($this->names($first ?? $arguments->getNode('template')), $given, $isAlone ? $this->shared($context) : $context);
        }
        if ('component' === $name && null !== $first) {
            foreach ($this->names($first) as $component) {
                $class = array_find_key($this->project->classes, fn (Stmt\ClassLike $class) => $class instanceof Stmt\Class_ && $component === ($this->componentOf($class)[0] ?? null));
                $template = null === $class ? self::templateOf($component) : $this->componentOf($this->project->classes[$class])[1] ?? '';
                $this->render([$template], $given->keys + (null === $class ? [] : ["\0this" => new Value(keys: [$class => new Value()])]));
            }

            return new Value();
        }
        if ('controller' === $name && null !== $first) {
            foreach ($this->names($first) as $controller) {
                $this->flow->invoke(str_contains($controller, '::') ? $controller : $controller.'::__invoke', $given->keys);
            }

            return new Value();
        }

        if ('is_granted' === $name) {
            $this->flow->granted(null, $values[1] ?? $values['object'] ?? $values['subject'] ?? new Value());
        }

        return \in_array($name, ['max', 'min', 'random', 'cycle'], true) ? Value::union(new Value(), ...array_values($values)) : new Value();
    }

    /** @param array<string, Value> $context */
    private function filter(FilterExpression $node, array &$context, Scope $scope): Value
    {
        $value = $this->visit($node->getNode('node'), $context, $scope);
        $name = $this->text($node->hasAttribute('name') ? $node->getAttribute('name') : $node->getNode('filter')->getAttribute('value'));
        foreach ($node->getNode('arguments') as $argument) {
            if ($argument instanceof ArrowFunctionExpression) {
                $own = $context;
                foreach ($argument->getNode('names') as $variable) {
                    $own[$this->text($variable->getAttribute('name'))] = $value->item();
                }
                $returned = $this->visit($argument->getNode('expr'), $own, $scope);
                if ('map' === $name) {
                    $value = new Value([], [...$returned->paths, ...$returned->items]);
                }
            } else {
                $added = $this->visit($argument, $context, $scope);
                $value = 'merge' === $name ? Value::union($value, $added) : $value;
            }
        }

        return match (true) {
            \in_array($name, self::ONE, true) => $value->item(),
            'map' === $name, \in_array($name, self::SAME, true) => $value,
            default => new Value(),
        };
    }

    /** @param array<string, Value> $context */
    private function attribute(GetAttrExpression $node, array &$context, Scope $scope): Value
    {
        $object = $node->getNode('node');
        $attribute = $node->getNode('attribute');
        $name = $attribute instanceof ConstantExpression ? $this->text($attribute->getAttribute('value')) : '';
        if ($object instanceof NameExpression && ('this' === $object->getAttribute('name') || 'computed' === $object->getAttribute('name')) && isset($context["\0this"])) {
            return $this->flow->attributeOf((string) array_key_first($context["\0this"]->keys), $name, $scope->name);
        }
        $value = $this->visit($object, $context, $scope);
        if ($node->hasNode('arguments')) {
            $this->visit($node->getNode('arguments'), $context, $scope);
        }
        if ('' === $name) {
            $this->visit($attribute, $context, $scope);

            return $value->item();
        }
        if (isset($value->keys[$name])) {
            return $value->keys[$name];
        }
        $isCollection = array_any($value->paths, static fn (Path $path) => [] !== $path->steps && Path::ITEM !== array_last($path->steps)) && [] !== $value->items;
        if ($isCollection) {
            return $this->onCollection($node, $name, $value, $scope);
        }

        return [] !== $value->paths ? $this->flow->attribute($value, $name, $scope->name) : (is_numeric($name) ? $value->item() : $value);
    }

    /** A method of a Collection of Doctrine: the template receives an array now. */
    private function onCollection(GetAttrExpression $node, string $name, Value $value, Scope $scope): Value
    {
        $path = $this->files[$scope->name] ?? '';
        $key = strtolower($name);
        $code = $this->code($node->getNode('node'));
        if (isset(self::ON_COLLECTION[$key]) && null !== $code) {
            $steps = implode('(?:\(\))?\.', array_map(static fn (string $step) => preg_quote($step, '/'), explode('.', $code)));
            $edit = ['/(?<![\w.])('.$steps.'(?:\(\))?)\.'.$name.'\b(?:\(\))?/', \sprintf(self::ON_COLLECTION[$key], '$1'), $name];
            if (!\in_array($edit, $this->edits[$path][$node->getTemplateLine()] ?? [], true)) {
                $this->edits[$path][$node->getTemplateLine()][] = $edit;
            }
        } elseif (method_exists(ReadableCollection::class, $name)) {
            $this->todos[$path][$node->getTemplateLine()]["the collections are arrays now, without $name()"] = true;
        }

        return 'first' === $key || 'last' === $key || is_numeric($name) ? $value->item() : new Value([], $value->items);
    }

    /** `article.author.tags`, as the template has it. */
    private function code(Node $node): ?string
    {
        if ($node instanceof NameExpression) {
            return $this->text($node->getAttribute('name'));
        }
        if (!$node instanceof GetAttrExpression || !$node->getNode('attribute') instanceof ConstantExpression) {
            return null;
        }
        $object = $this->code($node->getNode('node'));

        return null === $object ? null : $object.'.'.$this->text($node->getNode('attribute')->getAttribute('value'));
    }

    /** @return array<string, string> the changed templates, by path */
    public function converted(): array
    {
        $converted = [];
        foreach (array_unique([...array_keys($this->edits), ...array_keys($this->todos)]) as $path) {
            $lines = explode("\n", (string) file_get_contents($path));
            $new = $lines;
            foreach (array_unique([...array_keys($this->edits[$path] ?? []), ...array_keys($this->todos[$path] ?? [])]) as $number) {
                $line = $lines[$number - 1] ?? '';
                $changed = $line;
                $todos = $this->todos[$path][$number] ?? [];
                foreach ($this->edits[$path][$number] ?? [] as [$pattern, $code, $name]) {
                    $changed = (string) preg_replace($pattern, $code, $changed, count: $count);
                    if (0 === $count) {
                        $todos["the collections are arrays now, without $name()"] = true;
                    }
                }
                $first = self::start($lines, $number - 1);
                $indent = substr($lines[$first], 0, strspn($lines[$first], " \t"));
                // a comment ends the white space that `{%-` removes
                [$open, $close] = 1 === preg_match('/^\s*\{[{%]-/', $lines[$first]) ? ['{#- ', ' -#}'] : ['{# ', ' #}'];
                $comments = $changed === $line ? [] : [$indent.$open.Source::ORIGINAL.' '.str_replace('#}', '# }', trim($line)).$close];
                foreach (array_keys($todos) as $todo) {
                    $comments[] = $indent.$open.'TODO eyrie: '.$todo.$close;
                }
                $new[$number - 1] = $changed;
                if ([] !== $comments && !str_contains($lines[$first - 1] ?? '', Source::ORIGINAL)) {
                    $new[$first] = implode("\n", $comments)."\n".$new[$first];
                }
            }
            if ($new !== $lines) {
                $converted[$path] = implode("\n", $new);
            }
        }

        ksort($converted);

        return $converted;
    }

    /**
     * The line where the tag that holds a line starts: a comment cannot be inside of a tag.
     *
     * @param list<string> $lines
     */
    private static function start(array $lines, int $line): int
    {
        for ($i = $line; 0 < $i; --$i) {
            $before = implode("\n", \array_slice($lines, 0, $i));
            if (substr_count($before, '{{') + substr_count($before, '{%') <= substr_count($before, '}}') + substr_count($before, '%}')) {
                break;
            }
        }

        return $i;
    }
}
