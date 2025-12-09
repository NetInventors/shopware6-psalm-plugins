<?php

declare(strict_types=1);

namespace NetInventors\Shopware6PsalmPlugins\Util;

use PhpParser\NodeAbstract;
use Psalm\CodeLocation;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;

class SuppressedIssuesResolver
{
    public static function getSuppressedIssuesFromNode(
        NodeAbstract $node,
        StatementsSource $statementsSource,
    ): array {
        $comment        = $node->getDocComment();
        $parsedDocblock = null;

        if (null !== $comment) {
            try {
                $parsedDocblock = DocComment::parsePreservingLength($comment);
            } catch (DocblockParseException $e) {
                IssueBuffer::accepts(
                    new InvalidDocblock(
                        $e->getMessage(),
                        new CodeLocation($statementsSource, $node, null, true),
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

        if (null === $parsedDocblock || !isset($parsedDocblock->tags['psalm-suppress'])) {
            return [];
        }

        return \array_map(trim(...), $parsedDocblock->tags['psalm-suppress']);
    }
}
