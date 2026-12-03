<?php

declare(strict_types=1);

namespace Jensderond\PhpstanCraftcms\Rule;

use Jensderond\PhpstanCraftcms\Collector\AnalysedFileCollector;
use Jensderond\PhpstanCraftcms\Collector\ControllerActionCollector;
use Jensderond\PhpstanCraftcms\Helper\ActionRouteMap;
use Jensderond\PhpstanCraftcms\Helper\ActionRouteResolver;
use Jensderond\PhpstanCraftcms\Helper\TwigTemplateFinder;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;
use ReflectionException;
use ReflectionProperty;

/**
 * Validates that actionInput() calls in Twig templates reference valid controller action routes.
 *
 * @implements Rule<CollectedDataNode>
 */
final class TwigActionInputRule implements Rule
{
    /**
     * @param  list<string>  $templatePaths
     */
    public function __construct(
        private readonly ActionRouteMap $actionRouteMap,
        private readonly array $templatePaths,
    ) {}

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    /**
     * @param  CollectedDataNode  $node
     * @return list<RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        // PHPStan only runs this rule when some collector collected data.
        // AnalysedFileCollector, which the Twig ?? rule needs, always does, so
        // only run when another collector did too, as without it.
        if (! self::hasOtherCollectedData($node)) {
            return [];
        }

        // Gather all collected controller actions
        /** @var array<string, list<array{string, list<string>}>> $collectedData */
        $collectedData = $node->get(ControllerActionCollector::class);

        /** @var array<string, list<string>> $controllerActions */
        $controllerActions = [];

        foreach ($collectedData as $fileData) {
            foreach ($fileData as [$controllerFqcn, $methods]) {
                // Merge methods — a controller may appear from multiple files (traits, etc.)
                $existing = $controllerActions[$controllerFqcn] ?? [];
                $controllerActions[$controllerFqcn] = array_values(array_unique([...$existing, ...$methods]));
            }
        }

        // Merge autoloader-discovered controllers (plugins, Craft core) with collected data
        foreach ($this->actionRouteMap->getDiscoveredControllerActions() as $fqcn => $methods) {
            if (isset($controllerActions[$fqcn])) {
                continue;
            }
            $controllerActions[$fqcn] = $methods;
        }

        $validRoutes = ActionRouteResolver::buildValidRoutes(
            $this->actionRouteMap->getHandleMap(),
            $controllerActions,
        );

        // Scan Twig templates
        /** @var list<RuleError> $errors */
        $errors = [];

        foreach (TwigTemplateFinder::find($this->templatePaths) as $filePath) {
            $this->scanTwigFile($filePath, $validRoutes, $errors);
        }

        return $errors;
    }

    /**
     * Whether a collector other than AnalysedFileCollector collected data.
     */
    private static function hasOtherCollectedData(CollectedDataNode $node): bool
    {
        try {
            // Reads PHPStan's own node, not analysed code, so runtime reflection is right here.
            // @phpstan-ignore phpstanApi.runtimeReflection
            $collectedData = (new ReflectionProperty(CollectedDataNode::class, 'collectedData'))->getValue($node);
        } catch (ReflectionException) {
            return true;
        }

        if (! is_array($collectedData)) {
            return true;
        }

        foreach ($collectedData as $perCollector) {
            if (! is_array($perCollector) || array_diff_key($perCollector, [AnalysedFileCollector::class => true]) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $validRoutes
     * @param  list<RuleError>  $errors
     */
    private function scanTwigFile(string $filePath, array $validRoutes, array &$errors): void
    {
        $contents = file_get_contents($filePath);

        if ($contents === false) {
            return;
        }

        // Match actionInput('route/string') or actionInput("route/string")
        if (! preg_match_all('/actionInput\(\s*[\'"]([^\'"]+)[\'"]/m', $contents, $matches, PREG_OFFSET_CAPTURE)) {
            return;
        }

        foreach ($matches[1] as [$actionString, $offset]) {
            // Calculate line number from byte offset
            $line = substr_count($contents, "\n", 0, $offset) + 1;

            if (isset($validRoutes[$actionString])) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(
                sprintf('Action route "%s" does not match any controller action.', $actionString),
            )
                ->file($filePath)
                ->line($line)
                ->identifier('craftcms.invalidActionInput')
                ->build();
        }
    }
}
