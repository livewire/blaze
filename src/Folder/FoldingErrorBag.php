<?php

namespace Livewire\Blaze\Folder;

use Illuminate\Support\ViewErrorBag;
use Livewire\Blaze\Exceptions\UnsafeFoldException;

/**
 * Stands in for the shared $errors while folding, and stops the fold when it's read.
 *
 * Validation errors differ per request, but folded output is compiled once, so a component
 * that checks them, such as a select variant checking its name, would keep the result of
 * whichever request compiled the view. Every read goes through these methods.
 */
class FoldingErrorBag extends ViewErrorBag
{
    public function hasBag($key = 'default')
    {
        throw new UnsafeFoldException('Validation errors were read.');
    }

    public function getBag($key)
    {
        throw new UnsafeFoldException('Validation errors were read.');
    }

    public function getBags()
    {
        throw new UnsafeFoldException('Validation errors were read.');
    }
}
