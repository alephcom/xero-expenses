<?php

namespace App\Livewire\Admin;

use App\Models\AdminAuditEntry;
use Illuminate\Contracts\View\View;
use Livewire\WithPagination;

class Activity extends AdminPage
{
    use WithPagination;

    public function render(): View
    {
        return view('livewire.admin.activity', [
            'entries' => AdminAuditEntry::query()->with('user')->latest('id')->paginate(50),
        ]);
    }
}
