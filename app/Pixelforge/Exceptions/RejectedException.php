<?php

namespace App\Pixelforge\Exceptions;

/**
 * Permanent problem: sending the same request again will fail the same way.
 */
class RejectedException extends PixelforgeException {}
