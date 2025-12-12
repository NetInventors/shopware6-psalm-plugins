<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker;

use Doctrine\DBAL\Connection;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDeleteQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDropTableQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveTruncateQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\UnresolvableQuery;
use NetInventors\Shopware6PsalmPlugins\Util\Exception\CannotResolveExpressionException;
use NetInventors\Shopware6PsalmPlugins\Util\PrimitiveVariableResolver;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\Expression;
use Psalm\CodeLocation;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use Psalm\StatementsSource;
use Shopware\Core\Framework\Migration\MigrationStep;

class MigrationUpdateDestructiveChecker implements AfterFunctionLikeAnalysisInterface, PluginEntryPointInterface
{
    private const MIGRATION_METHODS_TO_SCAN = [ 'update' => true, 'updatedestructive' => true ];

    private const POSSIBLE_DESTRUCTIVE_METHODS_TO_SCAN = [ 'executestatement' => true, 'executequery' => true ];

    private const REGULAR_EXPRESSION = '/((?P<delete>delete(?:\s+low_priority|\s+quick|\s+ignore)*\s*from)|(?P<drop>drop(?:\s+temporary)?\s*table)|(?P<truncate>truncate(?:\s+table)?))/i';

    public function __invoke(RegistrationInterface $registration, \SimpleXMLElement|null $config = null): void
    {
        $registration->registerHooksFromClass(self::class);
    }

    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): ?bool
    {
        $statementsSource = $event->getStatementsSource();
        $className        = $statementsSource->getFQCLN();

        if (!$className) {
            return null;
        }

        $codebase = $event->getCodebase();

        if (!$codebase->classExtends($className, MigrationStep::class)) {
            return null;
        }

        $functionStorage     = $event->getFunctionLikeStorage();
        $migrationMethodName = null === $functionStorage->cased_name
            ? 'closure'
            : \strtolower($functionStorage->cased_name)
        ;

        if (
            !isset(self::MIGRATION_METHODS_TO_SCAN[$migrationMethodName])
            || !self::MIGRATION_METHODS_TO_SCAN[$migrationMethodName]
        ) {
            return null;
        }

        $statements = $event->getStmt()->getStmts();

        if (null === $statements) {
            return null;
        }

        $context = $event->getContext();

        foreach ($statements as $stmt) {
            if (!$stmt instanceof Expression) {
                continue;
            }

            if ($stmt->expr instanceof MethodCall) {
                $possibleDestructiveMethodName = \strtolower($stmt->expr->name->name);

                if (
                    !isset(self::POSSIBLE_DESTRUCTIVE_METHODS_TO_SCAN[$possibleDestructiveMethodName])
                    || !self::POSSIBLE_DESTRUCTIVE_METHODS_TO_SCAN[$possibleDestructiveMethodName]
                ) {
                    continue;
                }

                $varName = "\${$stmt->expr->var->name}";

                if (!isset($context->vars_in_scope[$varName])) {
                    continue;
                }

                $var  = $context->vars_in_scope[$varName];
                $type = $var->getId();

                if (
                    Connection::class !== $type
                    && !$codebase->classExtends($type, Connection::class)
                ) {
                    continue;
                }

                $arg = \array_find(
                    $stmt->expr->args,
                    static fn (Arg $arg) => 'sql' === $arg->name?->name
                ) ?? $stmt->expr->args[0] ?? null;

                if (null === $arg) {
                    continue;
                }

                try {
                    $stringToCheck = PrimitiveVariableResolver::resolve($arg->value, $statements);
                } catch (CannotResolveExpressionException $e) {
                    $suppress = self::getSuppressedIssuesFromStatement($stmt, $statementsSource);

                    IssueBuffer::accepts(
                        new UnresolvableQuery(
                            $e->getMessage(),
                            new CodeLocation($statementsSource, $stmt, null, true),
                        ),

                        $suppress + $statementsSource->getSuppressedIssues()
                    );

                    continue;
                }

                if (!\is_string($stringToCheck)) {
                    continue;
                }

                self::analyzeStatement($stringToCheck, $statementsSource, $stmt);
            }
        }

        return null;
    }

    private static function getSuppressedIssuesFromStatement(
        Expression $stmt,
        StatementsSource $statementsSource,
    ): array {
        $comment        = $stmt->getDocComment();
        $parsedDocblock = null;

        if (null !== $comment) {
            try {
                $parsedDocblock = DocComment::parsePreservingLength($comment);
            } catch (DocblockParseException $e) {
                IssueBuffer::accepts(
                    new InvalidDocblock(
                        $e->getMessage(),
                        new CodeLocation($statementsSource, $stmt, null, true),
                    ),
                );
            }

            if (null === $parsedDocblock) {
                try {
                    $parsedDocblock = DocComment::parsePreservingLength($comment, true);
                } catch (DocblockParseException $e) {
                    // already reported above
                }
            }
        }

        return null !== $parsedDocblock && isset($parsedDocblock->tags['psalm-suppress'])
            ? $parsedDocblock->tags['psalm-suppress']
            : [];
    }

    private static function analyzeStatement(
        string $value,
        StatementsSource $statementsSource,
        Expression $stmt,
    ): void {
        $matches = [];

        if (0 < \preg_match_all(self::REGULAR_EXPRESSION, $value, $matches, PREG_SET_ORDER)) {
            $suppress = self::getSuppressedIssuesFromStatement($stmt, $statementsSource);

            foreach ($matches as $set) {
                $set = \array_filter(\array_filter($set, \is_string(...), \ARRAY_FILTER_USE_KEY));

                foreach (\array_keys($set) as $match) {
                    $issue = match ($match) {
                        'delete'   => new DangerousDestructiveDeleteQuery(
                            "Dangerous usage of 'DELETE' in database migration found.",
                            new CodeLocation($statementsSource, $stmt)
                        ),

                        'drop'     => new DangerousDestructiveDropTableQuery(
                            "Dangerous usage of 'DROP TABLE' in database migration found.",
                            new CodeLocation($statementsSource, $stmt)
                        ),

                        'truncate' => new DangerousDestructiveTruncateQuery(
                            "Dangerous usage of 'TRUNCATE' in database migration found.",
                            new CodeLocation($statementsSource, $stmt)
                        ),
                    };

                    IssueBuffer::accepts($issue, $suppress + $statementsSource->getSuppressedIssues());
                }
            }
        }
    }
}
