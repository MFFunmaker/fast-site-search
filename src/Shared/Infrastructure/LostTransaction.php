<?php

namespace IkesFastSiteSearch\Shared\Infrastructure;

/**
 * The connection was lost in the middle of a transaction. WordPress connects again by itself and repeats the last
 * statement, but not those before it. So all of the transaction is undone except perhaps that one statement.
 */
final class LostTransaction extends DatabaseError {}
