<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

use RuntimeException;

/**
 * The database could not do what was asked. Nothing may be concluded from it, least of all that something doesn't exist.
 */
class DatabaseError extends RuntimeException {}
