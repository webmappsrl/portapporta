<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * oc:9221 — indice su addresses.user_id, usato dalla selezione dei destinatari push
 * e da ogni lettura degli indirizzi di un utente.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->index('user_id');
        });
    }

    public function down()
    {
        Schema::table('addresses', function (Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
    }
};
