<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\MigrationUpdateDestructiveChecker\Issue;

use Psalm\CodeLocation;
use Psalm\Issue\CodeIssue;

class UnresolvableQuery extends CodeIssue
{
    public function __construct(
        string $message,
        CodeLocation $code_location,
    ) {
        $message = <<<TEXT
$message
Psalm could not analyze the SQL query content at this location.
If you are sure this statement is safe and does not contain dangerous operations like TRUNCATE, DROP, or DELETE, you can suppress this warning using @psalm-suppress UnresolvableQuery.
TEXT;

        parent::__construct($message, $code_location);
    }
}
