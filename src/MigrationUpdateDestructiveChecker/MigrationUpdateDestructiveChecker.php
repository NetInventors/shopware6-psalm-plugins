<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker;

use Doctrine\DBAL\Connection;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDeleteQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDropTableQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveTruncateQuery;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt\Expression;
use Psalm\Codebase;
use Psalm\CodeLocation;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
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
        $migrationMethodName = \strtolower($functionStorage->cased_name);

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
                    static fn (\PhpParser\Node\Arg $arg) => 'sql' === $arg->name?->name
                ) ?? $stmt->expr->args[0] ?? null;

                if (null === $arg) {
                    continue;
                }

                $analyzer = new StatementsAnalyzer($statementsSource, $statementsSource->getNodeTypeProvider());

                ExpressionAnalyzer::analyze($analyzer, $arg->value, $context,);

                $exprType = $analyzer->node_data->getType($arg->value);

                if (null === $exprType) {
                    continue;
                }

                self::analyzeStatement($exprType->getSingleStringLiteral()->value, $statementsSource, $stmt);
            }
        }

        return null;
    }

    private static function analyzeStatement(
        string|null $value,
        StatementsSource $statementsSource,
        Expression $stmt,
    ): void {
        if (null === $value) {
            return;
        }

        $matches = [];

        if (0 < \preg_match_all(self::REGULAR_EXPRESSION, $value, $matches, PREG_SET_ORDER)) {
            $comment        = $stmt->getDocComment();
            $parsedDocblock = null;

            if (null !== $comment) {
                try {
                    $parsedDocblock = DocComment::parsePreservingLength($comment);
                } catch (DocblockParseException $e) {
                    IssueBuffer::maybeAdd(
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

            $suppress = null !== $parsedDocblock && isset($parsedDocblock->tags['psalm-suppress'])
                ? $parsedDocblock->tags['psalm-suppress']
                : []
            ;

            foreach ($matches as $set) {
                $set = \array_filter(\array_filter($set, \is_string(...), \ARRAY_FILTER_USE_KEY));

                foreach (\array_keys($set) as $match) {
                    $issue = match ($match) {
                        'delete' => new DangerousDestructiveDeleteQuery(
                            "Dangerous usage of 'DELETE' in database migration found.",
                            new CodeLocation($statementsSource, $stmt)
                        ),

                        'drop' => new DangerousDestructiveDropTableQuery(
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

    private static function isSubclassOf(Codebase $codebase, array $parentClasses, string $class): bool
    {
        foreach ($parentClasses as $parentClass) {
            if ($parentClass === $class || $codebase->classExtends($parentClass, $class)) {
                return true;
            }
        }

        return false;
    }
}
