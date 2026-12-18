<?php

/*
 * Mock users the mock Partner can sign in with. `email` null means "use the
 * target's clash_email". `email_changed` is used by the "use changed email"
 * switch (mover only).
 */
return [
    'users' => [
        'alice' => [
            'id' => 'mock-alice',
            'name' => 'Alice Mock',
            'email' => 'mock-alice@mock-partner.test',
            // Leading zeros on purpose.
            'company' => ['name' => 'Alice Mock Sdn Bhd', 'registrationNumber' => '000123456789'],
        ],
        'bob' => [
            'id' => 'mock-bob',
            'name' => 'Bob Mock',
            'email' => 'mock-bob@mock-partner.test',
        ],
        'clash' => [
            'id' => 'mock-clash',
            'name' => 'Clash Mock',
            'email' => null,
        ],
        'mover' => [
            'id' => 'mock-mover',
            'name' => 'Mover Mock',
            'email' => 'mock-mover@mock-partner.test',
            'email_changed' => 'mock-mover-2@mock-partner.test',
        ],
        // External ID equals a YYC mock user_id. The YYC mock (infominaAI-mock)
        // generates its user_ids, so this is the conventional fixed one.
        'yyc-twin' => [
            'id' => 'yyc-user-123',
            'name' => 'YYC Twin Mock',
            'email' => 'mock-yyc-twin@mock-partner.test',
        ],
    ],
];
