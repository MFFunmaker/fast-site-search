<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use RuntimeException;

/**
 * Another process works on the index now, because this one took too long. Nothing is wrong with the index or with the
 * posts, but this process has to stop.
 */
final class TakenOver extends RuntimeException {}
