<?php

namespace Tests\Feature;

use App\Item;
use App\Produksi;
use App\TargetProduksi;
use App\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SheetWebhookControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('target_produksi');
        Schema::dropIfExists('opname');
        Schema::dropIfExists('produksi');
        Schema::dropIfExists('aproval');
        Schema::dropIfExists('users');
        Schema::dropIfExists('item');

        Schema::create('item', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code')->nullable();
            $table->string('nama_item')->nullable();
            $table->integer('stock')->default(0);
            $table->string('status_aktif')->default('1');
            $table->timestamps();
        });

        Schema::create('target_produksi', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('item_id');
            $table->decimal('target_produksi', 12, 2)->default(0);
            $table->decimal('target_pesanan', 12, 2);
            $table->date('target_date')->nullable();
            $table->timestamps();
        });

        Schema::create('produksi', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('item_id');
            $table->integer('produksi1')->nullable();
            $table->integer('produksi2')->nullable();
            $table->integer('produksi3')->nullable();
            $table->integer('total_produksi')->nullable();
            $table->integer('penjualan_toko')->nullable();
            $table->integer('penjualan_pemesanan')->nullable();
            $table->integer('total_penjualan')->nullable();
            $table->integer('ket_rusak')->nullable();
            $table->integer('ket_lain')->nullable();
            $table->integer('total_lain')->nullable();
            $table->string('catatan')->nullable();
            $table->integer('stock_awal')->nullable();
            $table->integer('sisa_stock')->nullable();
            $table->timestamps();
        });

        Schema::create('opname', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('item_id');
            $table->integer('stock_masuk')->default(0);
            $table->integer('stock_akhir')->default(0);
            $table->integer('stock_toko')->default(0);
            $table->date('tanggal');
            $table->integer('stock_fisik_pagi')->nullable();
            $table->integer('stock_fisik_malam')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('level_id')->default(1);
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('aproval', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->string('rule');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_it_creates_target_produksi_from_sheet_payload()
    {
        Item::create([
            'code' => 'ABC-001',
            'nama_item' => 'Test Item',
        ]);

        $response = $this->postJson('/api/google-sheets', [
            'action' => 'save_target',
            'data' => [[
                'kode_item' => 'ABC-001',
                'tanggal' => '2026-08-04',
                'target_produksi' => 125,
            ]],
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('processed', 1);

        $this->assertDatabaseHas('target_produksi', [
            'item_id' => 1,
            'target_produksi' => '125.00',
            'target_pesanan' => '0.00',
            'target_date' => '2026-08-04',
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_target',
            'data' => [[
                'kode_item' => 'ABC-001',
                'tanggal' => '2026-08-04',
                'target_pesanan' => 20,
            ]],
        ])->assertStatus(200);

        $this->postJson('/api/google-sheets', [
            'action' => 'load_target',
            'date' => '2026-08-04',
        ])->assertStatus(200)
            ->assertJsonPath('data.0.target_produksi', 125)
            ->assertJsonPath('data.0.target_pesanan', 20);

        $this->assertDatabaseCount('target_produksi', 1);
    }

    public function test_airmadidi_updates_are_scoped_to_the_selected_date()
    {
        Carbon::setTestNow('2026-12-26 12:00:00');

        $item = Item::create([
            'code' => 'ABC-001',
            'nama_item' => 'Test Item',
            'stock' => 75,
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_airmadidi',
            'data' => [[
                'code' => 'ABC-001',
                'target_date' => '2026-12-25',
                'stock_awal' => 10,
                'realisasi' => 4,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->assertSame(75, $item->fresh()->stock);
        $this->assertDatabaseHas('produksi', [
            'item_id' => $item->id,
            'created_at' => '2026-12-25 00:00:00',
            'stock_awal' => 10,
            'sisa_stock' => 14,
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_airmadidi',
            'data' => [[
                'code' => 'ABC-001',
                'target_date' => '2026-12-25',
                'stock_awal' => 20,
                'realisasi' => 6,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->assertDatabaseCount('produksi', 1);
        $this->assertDatabaseCount('opname', 1);
        $this->assertSame(75, $item->fresh()->stock);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_airmadidi',
            'data' => [[
                'code' => 'ABC-001',
                'target_date' => '2026-12-26',
                'realisasi' => 3,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->assertDatabaseCount('produksi', 2);
        $this->assertDatabaseHas('produksi', [
            'item_id' => $item->id,
            'created_at' => '2026-12-25 00:00:00',
            'stock_awal' => 20,
            'sisa_stock' => 26,
        ]);
        $this->assertSame(78, $item->fresh()->stock);
    }

    public function test_historical_opname_does_not_change_master_stock()
    {
        Carbon::setTestNow('2026-12-26 12:00:00');

        $item = Item::create([
            'code' => 'ABC-001',
            'nama_item' => 'Test Item',
            'stock' => 75,
        ]);
        Produksi::create([
            'item_id' => $item->id,
            'created_at' => '2026-12-25 00:00:00',
            'stock_awal' => 30,
            'sisa_stock' => 30,
        ]);
        $user = User::create([
            'name' => 'Opname User',
            'email' => 'opname@example.com',
            'password' => bcrypt('secret'),
        ]);
        \Illuminate\Support\Facades\DB::table('aproval')->insert([
            'user_id' => $user->id,
            'rule' => '4',
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_opname',
            'username' => 'Opname User',
            'password' => 'secret',
            'tanggal' => '2026-12-25',
            'data' => [[
                'code' => 'ABC-001',
                'stock_toko' => 12,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_opname',
            'username' => 'Opname User',
            'password' => 'secret',
            'tanggal' => '2026-12-25',
            'data' => [[
                'code' => 'ABC-001',
                'stock_toko' => 13,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->assertSame(75, $item->fresh()->stock);
        $this->assertDatabaseHas('opname', [
            'item_id' => $item->id,
            'tanggal' => '2026-12-25',
            'stock_toko' => 13,
        ]);
        $this->assertDatabaseCount('opname', 1);
        $this->assertDatabaseHas('produksi', [
            'item_id' => $item->id,
            'created_at' => '2026-12-25 00:00:00',
            'stock_awal' => 30,
        ]);

        Produksi::create([
            'item_id' => $item->id,
            'created_at' => '2026-12-26 00:00:00',
            'stock_awal' => 75,
            'sisa_stock' => 75,
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'save_opname',
            'username' => 'Opname User',
            'password' => 'secret',
            'tanggal' => '2026-12-26',
            'data' => [[
                'code' => 'ABC-001',
                'stock_toko' => 14,
            ]],
        ])->assertStatus(200)->assertJsonPath('processed', 1);

        $this->assertSame(14, $item->fresh()->stock);
        $this->assertDatabaseCount('opname', 2);
        $this->assertDatabaseHas('produksi', [
            'item_id' => $item->id,
            'created_at' => '2026-12-26 00:00:00',
            'stock_awal' => 14,
        ]);
    }

    public function test_load_opname_uses_stock_opening_for_the_requested_date()
    {
        $item = Item::create([
            'code' => 'ABC-001',
            'nama_item' => 'Test Item',
            'stock' => 75,
        ]);
        Produksi::create([
            'item_id' => $item->id,
            'created_at' => '2026-12-25 00:00:00',
            'stock_awal' => 15,
            'produksi1' => 3,
            'total_penjualan' => 2,
            'ket_rusak' => 1,
            'ket_lain' => 4,
            'sisa_stock' => 100,
        ]);
        Produksi::create([
            'item_id' => $item->id,
            'created_at' => '2026-12-25 12:00:00',
            'stock_awal' => 20,
            'produksi1' => 10,
            'total_penjualan' => 5,
            'ket_rusak' => 2,
            'ket_lain' => 3,
            'sisa_stock' => 24,
        ]);
        \App\Opname::create([
            'item_id' => $item->id,
            'tanggal' => '2026-12-25',
            'stock_akhir' => 99,
        ]);

        $this->postJson('/api/google-sheets', [
            'action' => 'load_opname',
            'date' => '2026-12-25',
        ])->assertStatus(200)
            ->assertJsonPath('data.0.stock_awal', 20)
            ->assertJsonPath('data.0.produksi_sisa_stock', 24)
            ->assertJsonPath('data.0.stock_akhir', 20);
    }
}
