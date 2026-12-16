<?php

/**
 * PHPUnit bootstrap - NoteCipher needs no Joomla at all; only the exception
 * class carries the usual _JEXEC guard, so define it and load both files.
 */

\define('_JEXEC', 1);

require_once \dirname(__DIR__) . '/src/Extension/NoteDecryptionException.php';
require_once \dirname(__DIR__) . '/src/Extension/NoteCipher.php';
