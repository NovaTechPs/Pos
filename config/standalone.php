<?php

/*
 * The standalone desktop mode (BRANCH_SYNC_MODE=standalone): the device is the store's only server and works
 * without internet. Its subscription is unlocked by an activation code signed with the private key below,
 * which only the WaslaPOS team keeps; every device carries the public key to check the code.
 */
return [
    'public_key' => env('STANDALONE_LICENSE_PUBLIC_KEY', 'FxWfywfxzuC4gkyaEcp54PuKgxK4NOFkli3Jbnb3q3w='),

    'private_key' => env('STANDALONE_LICENSE_PRIVATE_KEY'),

    /** Days a new standalone store works before it needs an activation code. */
    'trial_days' => (int) env('STANDALONE_TRIAL_DAYS', 7),

    /** Days before the end of the subscription when the pages start warning about it. */
    'warning_days' => 7,

    /** A fingerprint of the computer, given by the desktop app, so an activation code works on one computer only. */
    'machine_id' => env('DESKTOP_MACHINE_ID'),
];
