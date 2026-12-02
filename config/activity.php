<?php

/**
 * Konfigurasi activity log.
 */
return [

    // Nama tampilan per model
    'subjects' => [
        App\Models\User::class            => 'User',
        App\Models\Sop::class             => 'SOP',
        App\Models\Dasg::class            => 'DASg',
        App\Models\RiskAssessment::class  => 'Risk Assessment',
        App\Models\Pattern::class         => 'Pattern',
        App\Models\PatternHistory::class  => 'Active Pattern',
        App\Models\Machine::class         => 'Machine',
        App\Models\Ncd::class             => 'Best Record (NCD)',
        App\Models\LinePerformance::class => 'Line Performance',
        App\Models\MarqueeText::class     => 'Marquee Text',
    ],

    // Field yang tidak pernah dicatat nilainya
    'hidden' => ['password', 'remember_token', 'created_at', 'updated_at'],

    // Label & warna badge per action
    'actions' => [
        'login'        => ['label' => 'Login',        'class' => 'bg-emerald-100 text-emerald-700'],
        'logout'       => ['label' => 'Logout',       'class' => 'bg-slate-100 text-slate-600'],
        'login_failed' => ['label' => 'Login Failed', 'class' => 'bg-amber-100 text-amber-700'],
        'created'      => ['label' => 'Created',      'class' => 'bg-sky-100 text-sky-700'],
        'updated'      => ['label' => 'Updated',      'class' => 'bg-indigo-100 text-indigo-700'],
        'deleted'      => ['label' => 'Deleted',      'class' => 'bg-red-100 text-red-700'],
    ],
];
