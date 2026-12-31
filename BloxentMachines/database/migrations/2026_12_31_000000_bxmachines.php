<?php

use App\Models\NotificationTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array LETTERS = [
        'bxmachines_ready' => ['Your server {{ $name }} is ready', "Your server **{{ \$name }}** is running. You find its address and how to sign in on its page.\n\nWe never send a password by mail.", 'Open the server', 'Tell me when a server is ready'],
        'bxmachines_ending' => ['Your server {{ $name }} will be deleted', "The service of **{{ \$name }}** has ended, so the server is switched off. On **{{ \$day }}** it is deleted with everything on it.\n\nIf you want to keep it or need your files, write to us before that day.", 'See the service', 'Tell me before a server is deleted'],
    ];

    public function up(): void
    {
        // The words first: a shop with other columns stops here, before a table is made.
        foreach (self::LETTERS as $key => [$subject, $body, $button, $ask]) {
            NotificationTemplate::firstOrNew(['key' => $key])->forceFill(['subject' => $subject, 'body' => "# $subject\n\n$body\n\n<div class=\"action\">\n<a class=\"button button-blue\" href=\"{{ \$url }}\">\n$button\n</a>\n</div>", 'enabled' => true, 'mail_enabled' => $key === 'bxmachines_ending' ? 'force' : 'choice_on', 'in_app_enabled' => 'choice_on', 'in_app_title' => $subject, 'in_app_body' => $button, 'in_app_url' => '{{ $url }}', 'edit_preference_message' => $ask])->save();
        }
        Schema::create('ext_bxmachines_kept', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->string('value', 190);
        });
        Schema::create('ext_bxmachines_machines', function (Blueprint $table): void {
            $table->id();
            // It stays when the service is deleted: there is still a machine somewhere that costs money.
            $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->foreignId('server_id')->nullable()->constrained('extensions')->nullOnDelete();
            $table->string('state', 12)->index();
            $table->string('was', 12)->nullable();
            $table->string('far_id', 60)->nullable()->index();
            $table->string('node', 80)->nullable();
            $table->json('what');
            $table->json('memo')->nullable();
            $table->json('places')->nullable();
            $table->text('word')->nullable();
            $table->text('next_word')->nullable();
            $table->string('job', 300)->nullable();
            $table->string('doing', 20)->nullable();
            $table->dateTime('job_at')->nullable();
            $table->boolean('held')->default(false);
            $table->string('note', 40)->nullable();
            $table->string('said', 300)->nullable();
            $table->unsignedSmallInteger('tries')->default(0);
            $table->string('told', 12)->nullable();
            $table->dateTime('made_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bxmachines_addresses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained('extensions')->cascadeOnDelete();
            $table->foreignId('machine_id')->nullable()->constrained('ext_bxmachines_machines')->nullOnDelete();
            $table->string('address', 45);
            $table->unsignedTinyInteger('version');
            $table->unsignedTinyInteger('prefix');
            $table->string('gateway', 45)->nullable();
            $table->boolean('is_on')->default(true);
            $table->dateTime('rests_until')->nullable();
            $table->unique(['server_id', 'address']);
        });
    }

    public function down(): void
    {
        foreach (['addresses', 'machines', 'kept'] as $one) {
            Schema::dropIfExists("ext_bxmachines_$one");
        }
        NotificationTemplate::whereIn('key', array_keys(self::LETTERS))->delete();
    }
};
