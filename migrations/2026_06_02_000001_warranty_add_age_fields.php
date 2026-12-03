<?php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Capsule\Manager as Capsule;

class WarrantyAddAgeFields extends Migration
{
    private $tableName = 'warranty';

    public function up()
    {
        $capsule = new Capsule();
        $capsule::schema()->table($this->tableName, function (Blueprint $table) {
            $table->integer('age_years')->nullable();
            $table->string('age_bucket')->nullable();
            $table->string('age_source')->nullable();
            $table->string('age_reference_date')->nullable();

            $table->index('age_years');
            $table->index('age_bucket');
            $table->index('age_source');
            $table->index('age_reference_date');
        });
    }

    public function down()
    {
        $capsule = new Capsule();
        $capsule::schema()->table($this->tableName, function (Blueprint $table) {
            $table->dropColumn('age_years');
            $table->dropColumn('age_bucket');
            $table->dropColumn('age_source');
            $table->dropColumn('age_reference_date');
        });
    }
}
