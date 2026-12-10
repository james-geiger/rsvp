<?php

// Only the settings that differ from Livewire's defaults; the rest come from
// vendor/livewire/livewire/config/livewire.php.

return [

    // New components get plain file names, without the ⚡ prefix.
    'make_command' => [
        'type' => 'sfc',
        'emoji' => false,
        'with' => [
            'js' => false,
            'css' => false,
            'test' => false,
        ],
    ],

];
