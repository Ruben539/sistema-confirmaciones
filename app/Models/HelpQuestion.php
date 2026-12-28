<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Question the help chat could not answer with resources/help/guia.md: what the guide is missing. */
class HelpQuestion extends Model
{
    protected $fillable = ['role', 'screen', 'question', 'times'];

    protected $casts = ['times' => 'integer'];

    public static function record(string $role, ?string $screen, string $question): void
    {
        $question = mb_substr(trim($question), 0, 500);
        $same = self::where('role', $role)->where('question', $question)->first();
        $same ? $same->increment('times') : self::create(['role' => $role, 'screen' => $screen, 'question' => $question, 'times' => 1]);
    }
}
