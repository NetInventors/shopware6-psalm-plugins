<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\RequireOnceEnforcer;

use NetInventors\Shopware6PsalmPlugins\RequireOnceEnforcer\Issue\PossibleCodeDuplication;
use PhpParser\Node\Expr\Include_;
use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

class RequireOnceEnforcer implements AfterExpressionAnalysisInterface, PluginEntryPointInterface
{
    public function __invoke(RegistrationInterface $registration, \SimpleXMLElement|null $config = null): void
    {
        $registration->registerHooksFromClass(self::class);
    }

    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): bool|null
    {
        $expr = $event->getExpr();

        if (!$expr instanceof Include_) {
            return null;
        }

        $type = $expr->type;

        if (Include_::TYPE_INCLUDE !== $type && Include_::TYPE_REQUIRE !== $type) {
            return null;
        }

        $statementsSource = $event->getStatementsSource();

        IssueBuffer::accepts(
            new PossibleCodeDuplication(
                'If you use require or include multiple times for the same file (e.g. in different modules or with nested code), the file will be included multiple times - which can lead to duplicate function definitions, constant conflicts or unexpected behaviour, for example. Use require_once or include_once instead.',
                new CodeLocation($statementsSource, $expr)
            ),

            $statementsSource->getSuppressedIssues(),
        );

        return null;
    }
}
