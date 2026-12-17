<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Figures of a published post as of a day, with where they come from:
     * read from the platform by the daily sync, or entered by a member from
     * the platform's insights. One row per post, source and day; counts are
     * lifetime totals on that day. Engagement figures the sync kept on the
     * post itself (`publications.metrics`) are copied in as read from the
     * platform on the day they were refreshed; those columns are left as
     * they are.
     */
    public function up(): void
    {
        Schema::create('publication_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('publication_id')->constrained()->cascadeOnDelete();
            $table->date('as_of');
            $table->string('source', 20);
            $table->unsignedBigInteger('reach')->nullable();
            $table->unsignedBigInteger('views')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('comments')->nullable();
            $table->unsignedBigInteger('shares')->nullable();
            $table->unsignedBigInteger('saves')->nullable();
            $table->unsignedBigInteger('clicks')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('recorded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['publication_id', 'source', 'as_of']);
            $table->index(['organization_id', 'workspace_id', 'as_of']);
        });

        DB::table('publications')
            ->whereNotNull('metrics')
            ->whereNotNull('metrics_updated_at')
            ->orderBy('id')
            ->each(function (object $publication): void {
                $metrics = json_decode((string) $publication->metrics, true);

                if (! is_array($metrics) || $metrics === []) {
                    return;
                }

                $count = fn (string ...$keys): ?int => collect($keys)->map(fn (string $key): mixed => $metrics[$key] ?? null)->filter(fn (mixed $value): bool => is_numeric($value))->map(intval(...))->first();

                DB::table('publication_insights')->insert([
                    'organization_id' => $publication->organization_id,
                    'workspace_id' => $publication->workspace_id,
                    'publication_id' => $publication->id,
                    'as_of' => substr((string) $publication->metrics_updated_at, 0, 10),
                    'source' => 'synced',
                    'likes' => $count('reactions', 'likes'),
                    'comments' => $count('comments'),
                    'shares' => $count('shares'),
                    'created_at' => $publication->metrics_updated_at,
                    'updated_at' => $publication->metrics_updated_at,
                ]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('publication_insights');
    }
};
