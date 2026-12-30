<?php

namespace Tests\Feature;

use App\Console\Commands\BackupRun;
use App\Models\Client;
use App\Models\User;
use App\Services\Warehouse\Backup;
use App\Services\Warehouse\ClientProvisioner;
use App\Services\Warehouse\RustfsAdmin;
use App\Services\Warehouse\Transfer;
use App\Services\Warehouse\Warehouse;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Prueba contra el RustFS local de verdad (infra/). Crea buckets "cli-prueba-*" y los borra al terminar. */
class WarehouseTest extends TestCase
{
    use DatabaseMigrations;

    private string $tmp;

    /** @var string[] */
    private array $buckets = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! @fsockopen(parse_url(config('warehouse.engines.rustfs.endpoint'), PHP_URL_HOST), parse_url(config('warehouse.engines.rustfs.endpoint'), PHP_URL_PORT) ?? 80, timeout: 2)) {
            $this->markTestSkipped('RustFS no esta corriendo (cd infra; docker compose up -d).');
        }
        $this->tmp = sys_get_temp_dir().'/warehouse-'.Str::random(8);
        mkdir($this->tmp.'/respaldo', 0777, true);
        config(['warehouse.backup_path' => $this->tmp.'/respaldo']);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp)) {
            $s3 = Warehouse::engine('rustfs')->s3();
            foreach ($this->buckets as $b) {
                foreach ($s3->getPaginator('ListObjectVersions', ['Bucket' => $b]) as $page) {
                    foreach (array_merge($page['Versions'] ?? [], $page['DeleteMarkers'] ?? []) as $v) {
                        $s3->deleteObject(['Bucket' => $b, 'Key' => $v['Key'], 'VersionId' => $v['VersionId']]);
                    }
                }
                $s3->deleteBucket(['Bucket' => $b]);
            }
            foreach (Client::whereNotNull('access_key')->get() as $c) {
                (new RustfsAdmin)->removeUser($c->access_key);
            }
            File::deleteDirectory($this->tmp);
        }
        parent::tearDown();
    }

    private function newClient(): array
    {
        $res = app(ClientProvisioner::class)->create('Prueba '.Str::random(8), 1, 'rustfs');
        $this->buckets[] = $res['client']->bucket;

        return [$res['client'], $res['credentials']];
    }

    private function s3With(array $cred): S3Client
    {
        return new S3Client([
            'version' => 'latest', 'region' => 'us-east-1', 'use_path_style_endpoint' => true, 'retries' => 0,
            'endpoint' => config('warehouse.engines.rustfs.endpoint'),
            'credentials' => ['key' => $cred['key'], 'secret' => $cred['secret']],
        ]);
    }

    private function assertDenied(callable $fn, string $what): void
    {
        try {
            $fn();
        } catch (S3Exception $e) {
            $this->assertSame(403, $e->getStatusCode(), "$what: ".$e->getAwsErrorCode());

            return;
        }
        $this->fail("$what debio rechazarse");
    }

    public function test_cada_llave_solo_ve_su_bucket_y_no_puede_destruir_el_historial(): void
    {
        [$a, $credA] = $this->newClient();
        [$b] = $this->newClient();
        $s3 = $this->s3With($credA);

        $v1 = $s3->putObject(['Bucket' => $a->bucket, 'Key' => 'x.txt', 'Body' => 'uno'])['VersionId'];
        $s3->putObject(['Bucket' => $a->bucket, 'Key' => 'x.txt', 'Body' => 'dos']);
        $this->assertSame('dos', (string) $s3->getObject(['Bucket' => $a->bucket, 'Key' => 'x.txt'])['Body']);
        $this->assertSame('uno', (string) $s3->getObject(['Bucket' => $a->bucket, 'Key' => 'x.txt', 'VersionId' => $v1])['Body']);

        $b->warehouse()->put($b->bucket, 'secreto.txt', 'ajeno');
        $this->assertDenied(fn () => $s3->getObject(['Bucket' => $b->bucket, 'Key' => 'secreto.txt']), 'leer otro bucket');
        $this->assertDenied(fn () => $s3->putObject(['Bucket' => $b->bucket, 'Key' => 'y', 'Body' => 'y']), 'escribir en otro bucket');
        $this->assertDenied(fn () => $s3->listObjectsV2(['Bucket' => $b->bucket]), 'listar otro bucket');
        $this->assertDenied(fn () => $s3->copyObject(['Bucket' => $a->bucket, 'Key' => 'robo', 'CopySource' => "$b->bucket/secreto.txt"]), 'copiar desde otro bucket');
        $this->assertNotContains($b->bucket, array_column($s3->listBuckets()['Buckets'] ?? [], 'Name'));

        $this->assertDenied(fn () => $s3->deleteObject(['Bucket' => $a->bucket, 'Key' => 'x.txt', 'VersionId' => $v1]), 'borrar una version');
        $this->assertDenied(fn () => $s3->putBucketVersioning(['Bucket' => $a->bucket, 'VersioningConfiguration' => ['Status' => 'Suspended']]), 'apagar versiones');
        $this->assertDenied(fn () => $s3->createBucket(['Bucket' => 'cli-intruso']), 'crear buckets');

        $s3->deleteObject(['Bucket' => $a->bucket, 'Key' => 'x.txt']);
        $this->assertCount(3, $a->warehouse()->versions($a->bucket, 'x.txt'), 'borrar deja las versiones y una marca');
    }

    public function test_bloquear_y_cambiar_llave_surten_efecto_en_el_motor(): void
    {
        [$c, $old] = $this->newClient();
        $p = app(ClientProvisioner::class);
        $try = fn ($cred) => $this->s3With($cred)->listObjectsV2(['Bucket' => $c->bucket]);

        $p->setBlocked($c, true);
        $this->assertDenied(fn () => $try($old), 'cliente bloqueado');
        $p->setBlocked($c, false);
        $try($old);

        $new = $p->rotateKey($c);
        $try($new);
        $this->assertDenied(fn () => $try($old), 'llave anterior');

        // Motor reinstalado: la llave registrada ya no existe ahi y aun asi se puede generar otra.
        (new RustfsAdmin)->removeUser($c->access_key);
        $try($p->rotateKey($c));
    }

    public function test_el_motor_aplica_el_limite_tambien_en_subidas_por_partes(): void
    {
        [$c, $cred] = $this->newClient();
        app(ClientProvisioner::class)->applyQuota($c, 20 * 1024 * 1024);
        $s3 = $this->s3With($cred);
        $s3->putObject(['Bucket' => $c->bucket, 'Key' => 'a', 'Body' => random_bytes(12 * 1024 * 1024)]);

        try {
            $s3->putObject(['Bucket' => $c->bucket, 'Key' => 'b', 'Body' => random_bytes(12 * 1024 * 1024)]);
            $this->fail('debio rechazarse por limite');
        } catch (S3Exception $e) {
            $this->assertStringContainsStringIgnoringCase('quota', $e->getMessage());
        }

        $w = $c->warehouse();
        $id = $w->startMultipart($c->bucket, 'c');
        try {
            foreach ([1, 2] as $n) {
                Http::withBody(random_bytes(8 * 1024 * 1024))->put($w->presignedPart($c->bucket, 'c', $id, $n))->throw();
            }
            $w->completeMultipart($c->bucket, 'c', $id, $w->uploadedParts($c->bucket, 'c', $id));
            $this->fail('debio rechazarse por limite (partes)');
        } catch (S3Exception|RequestException $e) {
            $this->assertStringContainsStringIgnoringCase('quota', $e->getMessage());
        }
    }

    public function test_subida_por_partes_se_retoma_y_no_cierra_incompleta(): void
    {
        [$c] = $this->newClient();
        $this->actingAs(User::factory()->create());
        $part = Warehouse::partSize(1);
        $body = random_bytes($part + 12345);
        $req = ['key' => 'carpeta ñ/grande (1).bin', 'size' => strlen($body), 'type' => 'application/pdf'];
        $url = fn ($id, $n) => $this->postJson(route('clients.multipart.part', $c), ['key' => $req['key'], 'upload_id' => $id, 'part' => $n])->assertOk()->json('url');

        $id = $this->postJson(route('clients.multipart.start', $c), $req)->assertOk()->json('upload_id');
        Http::withBody(substr($body, 0, $part))->put($url($id, 1))->throw();
        $this->postJson(route('clients.multipart.complete', $c), $req + ['upload_id' => $id])->assertStatus(409);

        $again = $this->postJson(route('clients.multipart.start', $c), $req + ['upload_id' => $id])->assertOk();
        $this->assertSame($id, $again->json('upload_id'));
        $this->assertSame([['n' => 1, 'size' => $part]], $again->json('parts'));

        Http::withBody(substr($body, $part))->put($url($id, 2))->throw();
        $this->postJson(route('clients.multipart.complete', $c), $req + ['upload_id' => $id])->assertOk();
        $w = $c->warehouse();
        $this->assertSame(hash('sha256', $body), hash('sha256', $w->get($c->bucket, $req['key'])));
        $this->assertSame('application/pdf', $w->s3()->headObject(['Bucket' => $c->bucket, 'Key' => $req['key']])['ContentType']);

        // Una subida que ya termino no se puede retomar: se abre otra.
        $this->assertNotSame($id, $this->postJson(route('clients.multipart.start', $c), $req + ['upload_id' => $id])->json('upload_id'));
    }

    public function test_respaldo_incremental_y_restauracion_con_versiones_y_borrados(): void
    {
        [$c] = $this->newClient();
        $w = $c->warehouse();
        $big = $this->tmp.'/grande.bin';
        file_put_contents($big, random_bytes(Warehouse::partSize(1) + 777));
        $w->s3()->putObject(['Bucket' => $c->bucket, 'Key' => 'docs/año 1.txt', 'Body' => 'v1', 'ContentType' => 'text/plain', 'Metadata' => ['origen' => 'prueba']]);
        $w->put($c->bucket, 'docs/año 1.txt', 'v2', 'text/plain');
        $w->put($c->bucket, 'borrado.txt', 'aun recuperable');
        $w->delete($c->bucket, 'borrado.txt');
        $w->put($c->bucket, '123', '');
        (new Transfer($w->s3()))->upload($c->bucket, [['file' => $big, 'key' => 'grande.bin', 'size' => filesize($big), 'etag' => Transfer::expectedEtag($big, filesize($big))]],
            fn ($i, $error) => $this->assertNull($error));

        $backup = new Backup;
        $this->assertSame(5, $backup->client($c)['new']);
        $this->travel(2)->seconds();
        $w->put($c->bucket, 'nuevo.txt', 'n');
        $this->assertSame(1, $backup->client($c)['new'], 'la segunda vez solo baja lo nuevo');
        $this->assertSame([], $backup->verify($c->bucket));

        $target = $this->buckets[] = $c->bucket.'-r';
        $backup->restore($c->bucket, $w, $target);
        $this->assertSame('v2', $w->get($target, 'docs/año 1.txt'));
        $versions = $w->versions($target, 'docs/año 1.txt');
        $this->assertCount(2, $versions);
        $oldest = end($versions);
        $this->assertSame('v1', $w->get($target, 'docs/año 1.txt', $oldest['VersionId']));
        $head = $w->s3()->headObject(['Bucket' => $target, 'Key' => 'docs/año 1.txt', 'VersionId' => $oldest['VersionId']]);
        $this->assertSame(['text/plain', ['origen' => 'prueba']], [$head['ContentType'], $head['Metadata']]);
        $deleted = $w->versions($target, 'borrado.txt');
        $this->assertTrue($deleted[0]['IsDeleteMarker'] || $deleted[1]['IsDeleteMarker']);
        $this->assertNotContains('borrado.txt', array_column($w->browse($target)['files'], 'Key'));
        $this->assertSame(hash_file('sha256', $big), hash('sha256', $w->get($target, 'grande.bin')));

        // No mezcla con un bucket que ya tiene cosas.
        $this->assertStringContainsString('ya tiene archivos', rescue(fn () => $backup->restore($c->bucket, $w, $target) && null, fn ($e) => $e->getMessage(), false));

        // Un byte danado en el respaldo se detecta.
        $blob = File::allFiles($this->tmp.'/respaldo/clientes/'.$c->bucket.'/datos')[0]->getPathname();
        file_put_contents($blob, 'x', FILE_APPEND);
        $this->assertCount(1, $backup->verify($c->bucket));
    }

    public function test_limpieza_del_respaldo_conserva_lo_que_aun_se_usa(): void
    {
        [$c] = $this->newClient();
        $w = $c->warehouse();
        $v = $w->put($c->bucket, 'viejo.txt', 'viejo');
        $w->put($c->bucket, 'sigue.txt', 'sigue');
        $backup = new Backup;
        $backup->client($c);
        $w->s3()->deleteObject(['Bucket' => $c->bucket, 'Key' => 'viejo.txt', 'VersionId' => $v]);
        $this->travel(100)->days();
        $this->assertSame(0, $backup->prune($c->bucket, 90), 'la ultima foto nunca se quita');
        $backup->client($c);
        $this->assertSame(1, $backup->prune($c->bucket, 90));
        $this->assertCount(1, $backup->snapshots($c->bucket));
        $this->assertSame([], $backup->verify($c->bucket));
    }

    public function test_importar_verifica_y_no_repite(): void
    {
        [$c] = $this->newClient();
        mkdir($this->tmp.'/origen/sub', 0777, true);
        file_put_contents($this->tmp.'/origen/sub/foto ñ.jpg', 'jpg');
        file_put_contents($this->tmp.'/origen/vacio.txt', '');
        $args = ['client' => $c->slug, 'path' => $this->tmp.'/origen', '--prefix' => 'archivos'];
        $this->artisan('warehouse:import', $args)->expectsOutputToContain('verificados: 2')->assertSuccessful();
        $this->artisan('warehouse:import', $args)->expectsOutputToContain('Ya estaban iguales: 2')->assertSuccessful();
        $this->assertSame('jpg', $c->warehouse()->get($c->bucket, 'archivos/sub/foto ñ.jpg'));
    }

    public function test_respaldar_todo_y_revision(): void
    {
        [$c] = $this->newClient();
        $c->warehouse()->put($c->bucket, 'a', 'a');
        $status = storage_path(BackupRun::STATUS_FILE);
        $before = is_file($status) ? file_get_contents($status) : null;
        try {
            $this->assertSame(0, Artisan::call('warehouse:backup', ['--verify' => true]), Artisan::output());
            $this->artisan('warehouse:check')->assertSuccessful();
            config(['warehouse.backup_path' => $this->tmp.'/sin-montar']);
            $this->artisan('warehouse:backup')->assertFailed();
            $this->artisan('warehouse:check')->assertFailed();
            $this->assertDirectoryDoesNotExist($this->tmp.'/sin-montar');
        } finally {
            $before === null ? @unlink($status) : file_put_contents($status, $before);
        }
    }

    public function test_restaurar_un_bucket_perdido_repone_su_limite(): void
    {
        [$c, $cred] = $this->newClient();
        $w = $c->warehouse();
        $version = $w->put($c->bucket, 'a.txt', 'a');
        (new Backup)->client($c);
        $w->s3()->deleteObject(['Bucket' => $c->bucket, 'Key' => 'a.txt', 'VersionId' => $version]);
        $w->s3()->deleteBucket(['Bucket' => $c->bucket]);
        $c->update(['quota_bytes' => 5 * 1024 * 1024]);

        $this->artisan('warehouse:restore', ['bucket' => $c->bucket, '--engine' => 'rustfs'])->assertSuccessful();

        $s3 = $this->s3With($cred);
        $this->assertSame('a', (string) $s3->getObject(['Bucket' => $c->bucket, 'Key' => 'a.txt'])['Body']);
        $this->expectExceptionMessageMatches('/quota/i');
        $s3->putObject(['Bucket' => $c->bucket, 'Key' => 'b', 'Body' => random_bytes(6 * 1024 * 1024)]);
    }

    public function test_panel_pide_sesion_y_muestra_la_llave_una_sola_vez(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->actingAs(User::factory()->create());
        $name = 'Prueba '.Str::random(8);
        $this->post(route('clients.store'), ['name' => $name, 'quota_gb' => 1, 'engine' => 'rustfs'])->assertRedirect();
        $c = Client::where('name', $name)->firstOrFail();
        $this->buckets[] = $c->bucket;
        $this->get(route('clients.show', $c))->assertOk()->assertSee('WAREHOUSE_SECRET=');
        $this->get(route('clients.show', $c))->assertOk()->assertDontSee('WAREHOUSE_SECRET=');
        $this->post(route('clients.store'), ['name' => $name, 'engine' => 'rustfs'])->assertSessionHasErrors('name');
        $this->get('/')->assertOk()->assertSee($name);
    }
}
