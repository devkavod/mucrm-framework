<?php

namespace MUCRM\Tests\support;

use MUCRM\engine\core\{config, kernel};
use MUCRM\engine\support\{image, s3_client, storage, uploaded_file, url_manager};
use PHPUnit\Framework\TestCase;

/**
 * storage (disco local e S3), image (GD) e os métodos novos de uploaded_file.
 */
class storage_image_test extends TestCase
{
    // Vazios até o setUp: se o teste for pulado, o tearDown não tem o que apagar.
    private string $uploads = '';
    private string $temp = '';
    private array $files = [];

    protected function setUp(): void
    {
        $this->files = $_FILES;

        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('GD com WebP indisponível.');
        }

        $this->uploads = kernel::base_path('public/uploads');
        $this->temp    = sys_get_temp_dir() . '/mucrm_storage_test_' . bin2hex(random_bytes(4));
        mkdir($this->temp);

        config::set('system.url', 'http://127.0.0.1/loja');
        url_manager::reset_cache();
        storage::flush();
    }

    public function test_image_that_does_not_fit_in_memory_is_refused_without_ending_the_request(): void
    {
        if (GD_BUNDLED !== 1) {
            $this->markTestSkipped('Esta GD não usa o memory_limit.');
        }

        // Só o cabeçalho de um PNG de 6000 x 6000: abrir pediria 144 MB.
        $header = 'IHDR' . pack('NNC5', 6000, 6000, 8, 6, 0, 0, 0);
        file_put_contents($this->temp . '/grande.png', "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header)));

        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1024 * 1024));

        try {
            image::open($this->temp . '/grande.png');
            $this->fail('A imagem deveria ter sido recusada.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('memory_limit', $e->getMessage());
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    protected function tearDown(): void
    {
        $this->remove($this->uploads);
        $this->remove($this->temp);

        config::set('system.url', null);
        config::set('storage', null);
        url_manager::reset_cache();
        storage::flush();
        $_FILES = $this->files;
    }

    public function test_local_disk_put_get_url_delete(): void
    {
        $path = storage::put('docs/a b.txt', 'olá');

        $this->assertSame('docs/a b.txt', $path);
        $this->assertFileExists($this->uploads . '/docs/a b.txt');
        $this->assertSame('olá', storage::get($path));
        $this->assertTrue(storage::exists($path));
        $this->assertSame('http://127.0.0.1/loja/uploads/docs/a%20b.txt', storage::url($path));
        $this->assertSame(storage::url($path), storage_url($path));

        $this->assertTrue(storage::delete($path));
        $this->assertFalse(storage::exists($path));
        $this->assertFalse(storage::delete(null));
        $this->assertSame('', storage_url(null));
        $this->assertSame('https://cdn.com/x.png', storage_url('https://cdn.com/x.png'));
    }

    public function test_paths_cannot_escape_the_disk(): void
    {
        foreach (['../config/system.php', 'a/../../x', 'a/./b', 'C:/Windows/x', ''] as $bad) {
            try {
                storage::put($bad, 'x');
                $this->fail("Aceitou o caminho [{$bad}].");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_leading_slash_stays_inside_the_disk(): void
    {
        $this->assertSame('etc/passwd', storage::put('/etc/passwd', 'x'));
        $this->assertFileExists($this->uploads . '/etc/passwd');
    }

    public function test_configured_disk_and_unknown_disk(): void
    {
        config::set('storage', ['disks' => ['private' => ['driver' => 'local', 'root' => $this->temp . '/private', 'url' => 'https://arquivos.loja.com']]]);

        storage::put('nota.txt', 'x', 'private');
        $this->assertFileExists($this->temp . '/private/nota.txt');
        $this->assertSame('https://arquivos.loja.com/nota.txt', storage::url('nota.txt', 'private'));

        config::set('storage', ['disks' => ['private' => ['driver' => 'local', 'root' => $this->temp . '/private']]]);

        try {
            storage::url('nota.txt', 'private');
            $this->fail('Disco sem url gerou URL.');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\InvalidArgumentException::class);
        storage::put('x.txt', 'x', 'nao_existe');
    }

    public function test_resize_keeps_proportion_and_never_upscales(): void
    {
        $image = image::open($this->make_png(1600, 800));

        $image->resize(1200);
        $this->assertSame([1200, 600], [$image->width(), $image->height()]);

        $image->resize(300, 100);
        $this->assertSame([200, 100], [$image->width(), $image->height()]);

        $image->resize(5000);
        $this->assertSame([200, 100], [$image->width(), $image->height()], 'Não aumenta.');
    }

    public function test_cover_crops_to_exact_size(): void
    {
        $image = image::open($this->make_png(1600, 900))->cover(400, 400);
        $this->assertSame([400, 400], [$image->width(), $image->height()]);

        $tall = image::open($this->make_png(300, 900))->cover(1600, 900);
        $this->assertSame([1600, 900], [$tall->width(), $tall->height()]);
    }

    public function test_convert_and_put_on_storage(): void
    {
        $path = image::open($this->make_png(800, 600))->resize(400)->webp(70)->put('products');

        $this->assertMatchesRegularExpression('~^products/[0-9a-f]{32}\.webp$~', $path);
        $this->assertSame('image/webp', getimagesize($this->uploads . '/' . $path)['mime']);
        $this->assertSame(400, getimagesize($this->uploads . '/' . $path)[0]);

        $jpg = image::open($this->make_png(100, 100))->jpg()->put('products', 'capa');
        $this->assertSame('products/capa.jpg', $jpg);
        $this->assertSame('image/jpeg', getimagesize($this->uploads . '/' . $jpg)['mime']);
    }

    public function test_bmp_output_and_input(): void
    {
        if (!function_exists('imagebmp')) {
            $this->markTestSkipped('GD sem suporte a BMP.');
        }

        // Grava em BMP de 24 bits (para sistemas legados que só leem bitmap).
        $bmp = image::open($this->make_png(200, 100))->cover(16, 12)->bmp();
        $this->assertSame('bmp', $bmp->extension());

        $file = $this->temp . '/logo.bmp';
        $bmp->save($file);

        $this->assertSame('BM', substr(file_get_contents($file), 0, 2));
        $info = getimagesize($file);
        $this->assertSame([16, 12], [$info[0], $info[1]]);

        // E também abre um BMP como entrada.
        $again = image::open($file);
        $this->assertSame([16, 12], [$again->width(), $again->height()]);
    }

    public function test_invalid_images_are_refused(): void
    {
        file_put_contents($this->temp . '/fake.jpg', '<?php echo 1;');

        $this->expectException(\InvalidArgumentException::class);
        image::open($this->temp . '/fake.jpg');
    }

    public function test_exif_orientation_is_applied(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('exif indisponível.');
        }

        // JPEG 40 x 20 com Orientation = 6 (foto de celular "deitada"): vira 20 x 40.
        $file = $this->make_jpeg_with_orientation(40, 20, 6);
        $image = image::open($file);

        $this->assertSame([20, 40], [$image->width(), $image->height()]);
    }

    public function test_uploaded_file_image_and_put(): void
    {
        $upload = uploaded_file::from_path($this->make_png(1000, 1000), 'foto.png');

        $path = $upload->image()->cover(300, 300)->webp()->put('banners');
        $this->assertStringStartsWith('banners/', $path);

        $pdf = $this->temp . '/manual.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $stored = uploaded_file::from_path($pdf)->put('manuals', 'manual-v1');
        $this->assertSame('manuals/manual-v1.pdf', $stored);
    }

    public function test_put_refuses_dangerous_files_even_with_image_name(): void
    {
        $php = $this->temp . '/shell.jpg';
        file_put_contents($php, "<?php echo 'oi'; ?>");

        try {
            uploaded_file::from_path($php)->put('products');
            $this->fail('Aceitou PHP.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $html = $this->temp . '/x.png';
        file_put_contents($html, '<html><script>alert(1)</script></html>');

        $this->expectException(\InvalidArgumentException::class);
        uploaded_file::from_path($html)->put('products');
    }

    public function test_many_reads_multiple_file_fields(): void
    {
        $_FILES = [
            'images' => [
                'name'     => ['a.png', 'b.png', 'c.png'],
                'type'     => ['image/png', 'image/png', 'image/png'],
                'tmp_name' => ['/tmp/a', '/tmp/b', ''],
                'error'    => [UPLOAD_ERR_OK, UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE],
                'size'     => [10, 20, 0],
            ],
            'avatar' => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 5],
        ];

        $files = request()->files('images');
        $this->assertCount(2, $files);
        $this->assertSame('b.png', $files[1]->get_client_original_name());
        $this->assertSame(20, $files[1]->size());

        $this->assertCount(1, uploaded_file::many('avatar'));
        $this->assertSame([], uploaded_file::many('nada'));
    }

    public function test_upload_not_from_http_is_refused(): void
    {
        // tmp_name que não veio de um upload HTTP (is_uploaded_file falso).
        $file = new uploaded_file(['name' => 'a.png', 'tmp_name' => $this->make_png(10, 10), 'error' => 0, 'size' => 1]);

        $this->expectException(\InvalidArgumentException::class);
        $file->image();
    }

    public function test_s3_urls(): void
    {
        $aws = new s3_client(['key' => 'k', 'secret' => 's', 'region' => 'sa-east-1', 'bucket' => 'loja']);
        $this->assertSame('https://loja.s3.sa-east-1.amazonaws.com/products/a%20b.webp', $aws->url('products/a b.webp'));

        $minio = new s3_client(['key' => 'k', 'secret' => 's', 'bucket' => 'loja', 'endpoint' => 'http://127.0.0.1:9000']);
        $this->assertSame('http://127.0.0.1:9000/loja/products/a.webp', $minio->url('products/a.webp'));

        config::set('storage', ['default' => 's3', 'disks' => ['s3' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'loja', 'url' => 'https://cdn.loja.com']]]);
        $this->assertSame('https://cdn.loja.com/products/a.webp', storage_url('products/a.webp'));
    }

    public function test_base_url_of_each_disk(): void
    {
        // Sem config/storage.php: public/uploads.
        $this->assertSame('http://127.0.0.1/loja/uploads', storage::base_url());

        // Cloudflare R2 com domínio público (AWS_URL).
        config::set('storage', ['default' => 's3', 'disks' => [
            's3'      => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'region' => 'auto', 'bucket' => 'loja',
                          'endpoint' => 'https://conta.r2.cloudflarestorage.com', 'url' => 'https://img.loja.com/'],
            'private' => ['driver' => 'local', 'root' => $this->temp . '/private'],
        ]]);
        $this->assertSame('https://img.loja.com', storage::base_url());
        $this->assertSame(storage::base_url() . '/products/a.webp', storage::url('products/a.webp'));
        $this->assertSame('', storage::base_url('private'), 'disco sem URL não é público.');

        // S3 sem domínio: o endereço do bucket.
        config::set('storage', ['default' => 's3', 'disks' => ['s3' => ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'loja', 'endpoint' => 'http://127.0.0.1:9000']]]);
        $this->assertSame('http://127.0.0.1:9000/loja', storage::base_url());
    }

    public function test_s3_signature_matches_aws_examples(): void
    {
        // Exemplos "GET Object" e "PUT Object" da documentação da AWS (Signature V4).
        $client = new s3_client([
            'key'    => 'AKIAIOSFODNN7EXAMPLE',
            'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'region' => 'us-east-1',
            'bucket' => 'examplebucket',
        ]);

        $time  = gmmktime(0, 0, 0, 5, 24, 2013);
        $empty = hash('sha256', '');

        $get = $client->authorization('GET', '/test.txt', '', [
            'host'                 => 'examplebucket.s3.amazonaws.com',
            'range'                => 'bytes=0-9',
            'x-amz-content-sha256' => $empty,
            'x-amz-date'           => '20130524T000000Z',
        ], $empty, $time);

        $this->assertStringEndsWith('Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $get);

        $body = hash('sha256', 'Welcome to Amazon S3.');
        $put  = $client->authorization('PUT', '/test%24file.text', '', [
            'host'                 => 'examplebucket.s3.amazonaws.com',
            'date'                 => 'Fri, 24 May 2013 00:00:00 GMT',
            'x-amz-storage-class'  => 'REDUCED_REDUNDANCY',
            'x-amz-content-sha256' => $body,
            'x-amz-date'           => '20130524T000000Z',
        ], $body, $time);

        $this->assertStringEndsWith('Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $put);
    }

    /**
     * Roda contra um S3 de verdade só quando MUCRM_TEST_S3_ENDPOINT está definido
     * (ex.: MinIO local: docker run -p 9000:9000 minio/minio server /data).
     */
    public function test_s3_live_round_trip(): void
    {
        $endpoint = getenv('MUCRM_TEST_S3_ENDPOINT');

        if (!$endpoint) {
            $this->markTestSkipped('Defina MUCRM_TEST_S3_ENDPOINT (e _KEY, _SECRET, _BUCKET) para testar com um S3 real.');
        }

        config::set('storage', ['default' => 's3', 'disks' => ['s3' => [
            'driver'   => 's3',
            'endpoint' => $endpoint,
            'key'      => getenv('MUCRM_TEST_S3_KEY'),
            'secret'   => getenv('MUCRM_TEST_S3_SECRET'),
            'bucket'   => getenv('MUCRM_TEST_S3_BUCKET'),
        ]]]);

        $path = image::open($this->make_png(500, 500))->resize(100)->webp()->put('tests/ação');

        $this->assertTrue(storage::exists($path));
        $this->assertSame('image/webp', getimagesizefromstring(storage::get($path))['mime']);
        $this->assertTrue(storage::delete($path));
        $this->assertFalse(storage::exists($path));
        $this->assertNull(storage::get($path));
    }

    private function make_png(int $width, int $height): string
    {
        $gd = imagecreatetruecolor($width, $height);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 30, 30));

        $file          = $this->temp . '/img_' . count(glob($this->temp . '/*')) . '.png';
        imagepng($gd, $file);

        return $file;
    }

    /**
     * JPEG com um bloco APP1/EXIF mínimo contendo só a tag Orientation.
     */
    private function make_jpeg_with_orientation(int $width, int $height, int $orientation): string
    {
        $gd = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($gd);
        $jpeg = (string) ob_get_clean();

        // TIFF little-endian: cabeçalho + IFD com 1 entrada (0x0112 SHORT = orientação).
        $tiff = 'II' . pack('v', 42) . pack('V', 8)
            . pack('v', 1)
            . pack('v', 0x0112) . pack('v', 3) . pack('V', 1) . pack('v', $orientation) . pack('v', 0)
            . pack('V', 0);

        $exif = "Exif\0\0" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;

        $file = $this->temp . '/exif.jpg';
        file_put_contents($file, substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2));

        return $file;
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->remove($path . '/' . $item);
            }
        }

        rmdir($path);
    }
}
