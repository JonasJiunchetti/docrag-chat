<?php

namespace App\Http\Controllers\Fixtures;

use App\Models\Document;
use App\Models\User;

class ControllerQueries
{
    public function staticCalls(): void
    {
        User::query();
        Document::find(1);
        User::create([]);
    }

    public function instanceCalls(User $user, Document $document): void
    {
        $user->save();
        $document->delete();
        $document->load('uploader');
        $document->uploader()->get();
        User::class;
    }

    public function harmless(User $user, User $other): bool
    {
        $user->fill(['name' => 'x']);

        return $user->is($other) && $user->isActive();
    }
}
