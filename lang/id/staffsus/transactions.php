<?php

return [
    'sections' => [
        'transaction_metadata' => 'Metadata Transaksi',
    ],
    'fields' => [
        'transaction_id' => 'ID Transaksi',
        'time' => 'Waktu',
        'type' => 'Tipe',
        'category' => 'Kategori',
        'sub_category' => 'Sub Kategori',
        'wallet_id' => 'ID Wallet',
        'family_id' => 'ID Family',
        'personal' => 'Personal',
        'transfer_id' => 'ID Transfer',
        'transfer_direction' => 'Sisi Transfer',
        'user_id' => 'ID Pengguna',
        'deleted_at' => 'Dihapus Pada',
        'amount' => 'Jumlah',
        'note' => 'Catatan',
        'status' => 'Status',
        'placeholder_empty' => '—',
        'encrypted_zero_knowledge' => 'Terenkripsi (zero-knowledge)',
        'encrypted_short' => 'terenkripsi',
    ],
    'statuses' => [
        'deleted' => 'Dihapus',
        'active' => 'Aktif',
    ],
    'transfer_directions' => [
        'out' => 'Keluar (wallet asal)',
        'in' => 'Masuk (wallet tujuan)',
    ],
    'filters' => [
        'type' => 'Tipe',
        'category' => 'Kategori',
        'wallet_id' => 'ID Wallet',
        'from' => 'Dari',
        'until' => 'Sampai',
    ],
    'empty_description' => 'Transaksi muncul di sini setelah pengguna mencatatnya di aplikasi. Longgarkan filter jika Anda mengharapkan ada data.',
];
