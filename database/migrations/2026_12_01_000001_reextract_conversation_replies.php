<?php

use App\Services\Messaging\ReplyExtractor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prepočíta zobrazenú odpoveď prijatých správ po doplnení hlavičiek citácie
 * (slovenský Gmail, freemaily). Celý text ostáva v body_text.
 */
return new class extends Migration
{
    public function up(): void
    {
        $extractor = new ReplyExtractor;

        DB::table('conversation_messages')
            ->where('direction', 'in')
            ->whereNotNull('reply_text')
            ->select(['id', 'body_text', 'reply_text'])
            ->chunkById(200, function ($messages) use ($extractor) {
                foreach ($messages as $message) {
                    $reply = $extractor->extract($message->body_text);

                    // Len skracujeme: pri správe, kde je samá citácia, by sa inak zobrazila celá.
                    if ($reply !== '' && mb_strlen($reply) < mb_strlen($message->reply_text)) {
                        DB::table('conversation_messages')->where('id', $message->id)->update(['reply_text' => $reply]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Pôvodný výrez sa neobnovuje – dá sa kedykoľvek odvodiť z body_text.
    }
};
