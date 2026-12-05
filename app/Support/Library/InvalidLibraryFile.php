<?php

namespace App\Support\Library;

use RuntimeException;

/** An uploaded file that is not a library export this app can read: nothing of it is imported. */
class InvalidLibraryFile extends RuntimeException {}
