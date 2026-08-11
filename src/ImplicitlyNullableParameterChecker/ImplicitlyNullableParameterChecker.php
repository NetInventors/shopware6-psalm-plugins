<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\ImplicitlyNullableParameterChecker;

use NetInventors\Shopware6PsalmPlugins\ImplicitlyNullableParameterChecker\Issue\ImplicitlyNullableParameter;
use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Identifier;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\UnionType;
use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

class ImplicitlyNullableParameterChecker implements AfterFunctionLikeAnalysisInterface, PluginEntryPointInterface
{
    public function __invoke(RegistrationInterface $registration, \SimpleXMLElement|null $config = null): void
    {
        $registration->registerHooksFromClass(self::class);
    }

    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): bool|null
    {
        foreach ($event->getStmt()->getParams() as $param) {
            if (self::isImplicitlyNullable($param)) {
                self::reportIssue($event, $param);
            }
        }

        return null;
    }

    private static function isImplicitlyNullable(Param $param): bool
    {
        if (!$param->type instanceof Node) {
            return false;
        }

        if (!$param->default instanceof ConstFetch) {
            return false;
        }

        if ('null' !== \strtolower($param->default->name->toString())) {
            return false;
        }

        return !self::isAlreadyNullable($param->type) && !self::isMixed($param->type);
    }

    private static function isAlreadyNullable(Node $type): bool
    {
        if ($type instanceof NullableType) {
            return true;
        }

        if ($type instanceof UnionType) {
            foreach ($type->types as $subType) {
                if ($subType instanceof Identifier && 'null' === \strtolower($subType->name)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isMixed(Node $type): bool
    {
        return $type instanceof Identifier && 'mixed' === \strtolower($type->name);
    }

    private static function reportIssue(AfterFunctionLikeAnalysisEvent $event, Param $param): void
    {
        $statementsSource = $event->getStatementsSource();
        $paramName        = $param->var instanceof Node\Expr\Variable && \is_string($param->var->name)
            ? '$' . $param->var->name
            : 'the parameter'
        ;

        IssueBuffer::accepts(
            new ImplicitlyNullableParameter(
                \sprintf(
                    'Implicitly marking %s as nullable is deprecated since PHP 8.4. Use an explicit nullable type instead (e.g. "?string" or "string|null").',
                    $paramName,
                ),
                new CodeLocation($statementsSource, $param),
            ),
            $statementsSource->getSuppressedIssues(),
        );
    }
}
