<?php

namespace Forest\Apm\Tests\Fixtures;

use Illuminate\Mail\Mailable;

class ForestWelcomeMail extends Mailable
{
    public function build()
    {
        return $this->subject('Welcome')->html('<p>hi</p>');
    }
}
