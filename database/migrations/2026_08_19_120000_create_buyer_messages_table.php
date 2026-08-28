<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The courtesy message sent to a buyer once their order is paid.
 *
 * Recorded rather than fired and forgotten, for three reasons. It must go out
 * exactly once per order, and a stored row with a unique key is what guarantees
 * that rather than hoping the trigger never runs twice. It has to be auditable,
 * because it goes out under the client's store name to every customer. And when the
 * marketplace refuses it, the message needs somewhere to wait rather than vanishing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('buyer_messages', function (Blueprint $table) {
            $table->id();

            $table->string('marketplace', 16)->default('g2g');
            $table->string('order_reference', 191);

            $table->text('body');

            /*
             * pending   composed, not yet accepted by the marketplace
             * sent      the marketplace accepted it
             * failed    the marketplace refused it, see error
             * skipped   deliberately not sent, e.g. messaging disabled
             */
            $table->string('status', 16)->default('pending')->index();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();

            $table->timestamps();

            // One message per order, enforced here rather than by checking first,
            // so two concurrent webhooks cannot both decide to send it.
            $table->unique(['marketplace', 'order_reference'], 'buyer_messages_unique_per_order');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('buyer_messages');
    }
};
