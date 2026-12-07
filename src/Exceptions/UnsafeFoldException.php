<?php

namespace Livewire\Blaze\Exceptions;

/**
 * Thrown while folding when a dynamic value reaches a prop that isn't safe to fold,
 * such as an attribute forwarded to a child component that branches on it.
 * The component is then compiled without folding instead.
 */
class UnsafeFoldException extends \Exception
{
}
