<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * Marks a WordPress `query` filter listener that only observes application SQL passively and does not need to see
 * bulk index table writes routed through native mysqli prepared statements.
 */
interface PassiveQueryFilter {
}
