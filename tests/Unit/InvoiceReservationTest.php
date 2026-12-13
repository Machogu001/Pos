<?php

namespace Tests\Unit;

use App\Utils\TransactionUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InvoiceReservationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('invoice_schemes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('business_id');
            $table->string('scheme_type');
            $table->string('prefix');
            $table->string('number_type');
            $table->integer('start_number');
            $table->integer('invoice_count');
            $table->integer('total_digits');
            $table->timestamps();
        });
        DB::table('invoice_schemes')->insert([
            'id' => 1, 'business_id' => 1, 'scheme_type' => 'blank', 'prefix' => 'SNV',
            'number_type' => 'sequential', 'start_number' => 1, 'invoice_count' => 0, 'total_digits' => 4,
        ]);
    }

    public function test_reservation_survives_a_later_sale_rollback(): void
    {
        $util = app(TransactionUtil::class);
        $this->assertSame('SNV0001', $util->reserveFinalInvoiceNumber(1, null, 1));
        DB::beginTransaction();
        DB::rollBack();
        $this->assertSame('SNV0002', $util->reserveFinalInvoiceNumber(1, null, 1));
    }

    public function test_reservation_refuses_to_run_inside_an_existing_transaction(): void
    {
        DB::beginTransaction();
        try {
            $this->expectException(\RuntimeException::class);
            app(TransactionUtil::class)->reserveFinalInvoiceNumber(1, null, 1);
        } finally {
            DB::rollBack();
        }
    }
}
