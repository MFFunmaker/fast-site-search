<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use RuntimeException;

/**
 * An index may have only a part of a change. Nobody knows which part, so it has to be made again.
 */
final class DamagedIndex extends RuntimeException {}
