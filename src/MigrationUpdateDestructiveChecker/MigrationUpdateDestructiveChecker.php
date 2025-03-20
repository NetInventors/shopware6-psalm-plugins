<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker;

use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDeleteQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveDropTableQuery;
use NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue\DangerousDestructiveTruncateQuery;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use Psalm\Codebase;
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
use Psalm\Storage\ClassLikeStorage;
use Shopware\Core\Framework\Migration\MigrationStep;

class MigrationUpdateDestructiveChecker implements AfterFunctionLikeAnalysisInterface, PluginEntryPointInterface
{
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

        $codebase     = $event->getCodebase();
        $classStorage = $codebase->classlike_storage_provider->get($className);

        if (!self::isSubclassOfMigrationStep($classStorage, $codebase)) {
            return null;
        }

        $functionStorage = $event->getFunctionLikeStorage();

        if ('updatedestructive' !== \strtolower($functionStorage->cased_name)) {
            return null;
        }

        $statements = $event->getStmt()->getStmts();

        if (null === $statements) {
            return null;
        }

        foreach ($statements as $stmt) {
            if (!$stmt instanceof Expression) {
                continue;
            }

            if ($stmt->expr instanceof Assign) {
                if (!$stmt->expr->expr instanceof String_) {
                    continue;
                }

                self::analyzeStatement($stmt->expr->expr->getAttribute('rawValue'), $statementsSource, $stmt);

                continue;
            }

            if ($stmt->expr instanceof MethodCall) {
                foreach ($stmt->expr->args as $arg) {
                    if (!$arg->value instanceof String_) {
                        continue;
                    }

                    self::analyzeStatement($arg->value->getAttribute('rawValue'), $statementsSource, $stmt);
                }
            }
        }

        return null;
    }

    private const REGULAR_EXPRESSION = '/((?P<delete>delete(?:\s+low_priority|\s+quick|\s+ignore)*\s*from)|(?P<drop>drop(?:\s+temporary)?\s*table)|(?P<truncate>truncate(?:\s+table)?))/i';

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

    private static function isSubclassOfMigrationStep(ClassLikeStorage $classStorage, Codebase $codebase): bool
    {
        $migrationClass = MigrationStep::class;

        foreach ($classStorage->parent_classes as $parentClass) {
            if ($parentClass === $migrationClass || $codebase->classExtends($parentClass, $migrationClass)) {
                return true;
            }
        }

        return false;
    }
}
