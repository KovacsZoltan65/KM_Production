<?php

namespace App\Exceptions;

/** Internal signal: only a command-identity INSERT conflict may enter the replay path. */
class RmaCommandIdentityConflict extends \RuntimeException {}
