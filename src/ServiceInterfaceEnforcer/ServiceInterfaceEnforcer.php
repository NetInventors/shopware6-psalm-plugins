<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\ServiceInterfaceEnforcer;

use NetInventors\Shopware6PsalmPlugins\ServiceInterfaceEnforcer\Issue\ConcreteServiceInjectedInsteadOfInterface;
use NetInventors\Shopware6PsalmPlugins\ServiceInterfaceEnforcer\Issue\UnnecessaryConcreteServiceInjectedInsteadOfInterfaceSupression;
use NetInventors\Shopware6PsalmPlugins\Util\SuppressedIssuesResolver;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;

class ServiceInterfaceEnforcer implements AfterFunctionLikeAnalysisInterface, PluginEntryPointInterface
{
    public function __invoke(RegistrationInterface $registration, \SimpleXMLElement|null $config = null): void
    {
        ServiceInterfaceEnforcerConfig::init($config);
        $registration->registerHooksFromClass(self::class);
    }

    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): bool|null
    {
        $stmt = $event->getStmt();

        if (!$stmt instanceof ClassMethod) {
            return null;
        }

        if ('__construct' !== $stmt->name->toString()) {
            return null;
        }

        $statementsSource = $event->getStatementsSource();
        $codebase         = $statementsSource->getCodebase();

        foreach ($stmt->params as $param) {
            if (!$param->type instanceof Name) {
                continue;
            }

            $fqcn = $param->type->getAttribute('resolvedName');

            if (null === $fqcn) {
                continue;
            }

            if ($codebase->classlikes->interfaceExists($fqcn)) {
                continue;
            }

            if (!$codebase->classlikes->classExists($fqcn)) {
                continue;
            }

            if (\in_array($fqcn, ServiceInterfaceEnforcerConfig::getSuppressedInterfaces(), true)) {
                continue;
            }

            $storage = $codebase->classlike_storage_provider->get($fqcn);

            if ([] === $storage->direct_class_interfaces) {
                continue;
            }

            $suppressed = SuppressedIssuesResolver::getSuppressedIssuesFromNode($param, $statementsSource);

            if (\in_array('ConcreteServiceInjectedInsteadOfInterface', $suppressed, true)) {
                $unneccessarySuppresses = ServiceInterfaceEnforcerConfig::filterUnsuppressedInterfaces(
                    $storage->direct_class_interfaces,
                );

                $diff = \array_diff($storage->direct_class_interfaces, $unneccessarySuppresses);

                if ([] !== $unneccessarySuppresses && [] === $diff) {
                    IssueBuffer::accepts(
                        new UnnecessaryConcreteServiceInjectedInsteadOfInterfaceSupression(
                            \sprintf(
                                'Unnecessary usage of @psalm-suppress ConcreteServiceInjectedInsteadOfInterface, interface(s) "%s" was/were suppressed via plugin configuration.',
                                \implode('", "', $unneccessarySuppresses),
                            ),

                            new CodeLocation($statementsSource, $param->type),
                        ),
                    );

                    continue;
                }
            }

            $interfaces = ServiceInterfaceEnforcerConfig::filterSuppressedInterfaces(
                $storage->direct_class_interfaces,
            );

            if ([] === $interfaces) {
                continue;
            }

            IssueBuffer::accepts(
                new ConcreteServiceInjectedInsteadOfInterface(
                    "Concrete service $fqcn is injected although it implements an interface. Please inject the interface instead.",
                    new CodeLocation($statementsSource, $param->type),
                ),

                $suppressed,
            );
        }

        return null;
    }
}
