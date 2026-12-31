<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * The lock had expired, and another process has it now.
 */
final class LostLock extends DatabaseError {}
