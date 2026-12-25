<?php

return [
    'label' => 'Permintaan Hapus Wallet',
    'plural_label' => 'Permintaan Hapus Wallet',
    'fields' => [
        'requested_by' => 'Diajukan Oleh (User ID)',
        'requested_at' => 'Diajukan Pada',
        'last_frozen_at' => 'Terakhir Dibekukan',
        'never_frozen' => 'Belum pernah',
    ],
    'statuses' => [
        'requested' => 'Diajukan',
    ],
    'actions' => [
        'approve' => 'Setujui',
        'reject' => 'Tolak',
    ],
    'modals' => [
        'approve_description' => 'Wallet akan dihapus permanen. Aksi ini tidak dapat dibatalkan.',
        'reject_description' => 'Permintaan dihapus dan wallet tetap tidur.',
    ],
    'notifications' => [
        'approved' => 'Wallet dihapus',
        'rejected' => 'Permintaan ditolak',
        'failed' => 'Permintaan tidak bisa diproses',
    ],
];
