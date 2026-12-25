<?php

return [
    'label' => 'Wallet Delete Request',
    'plural_label' => 'Wallet Delete Requests',
    'fields' => [
        'requested_by' => 'Requested By (User ID)',
        'requested_at' => 'Requested At',
        'last_frozen_at' => 'Last Frozen',
        'never_frozen' => 'Never',
    ],
    'statuses' => [
        'requested' => 'Requested',
    ],
    'actions' => [
        'approve' => 'Approve',
        'reject' => 'Reject',
    ],
    'modals' => [
        'approve_description' => 'The wallet will be permanently deleted. This action cannot be undone.',
        'reject_description' => 'The request will be removed and the wallet stays asleep.',
    ],
    'notifications' => [
        'approved' => 'Wallet deleted',
        'rejected' => 'Request rejected',
        'failed' => 'Could not process the request',
    ],
];
