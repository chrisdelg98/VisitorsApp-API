<?php

namespace Tests\Feature;

use App\Models\Station;
use App\Models\Visit;
use App\Models\VisitImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VisitImageTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function upload(Visit $visit, Station $station, string $name, ?string $bytes = null)
    {
        // A real file on purpose: UploadedFile::fake() reports a MIME type guessed
        // from the name, which would hide exactly what these tests check.
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $bytes ?? base64_decode(self::PNG));
        $file = new UploadedFile($path, $name, 'image/png', null, true);

        return $this->post(
            "/api/v1/visits/{$visit->id}/images",
            ['type' => 'doc_front', 'image' => $file],
            ['X-API-Key' => $station->api_key, 'Accept' => 'application/json']
        );
    }

    public function test_upload_and_download_round_trip(): void
    {
        $station = Station::factory()->create();
        $visit   = Visit::factory()->for($station)->create();

        $this->upload($visit, $station, 'front.png')
            ->assertCreated()
            ->assertJsonStructure(['success', 'message', 'data' => ['id', 'visit_id', 'type', 'url', 'created_at']]);

        $response = $this->get("/api/v1/visits/{$visit->id}/images/doc_front", ['X-API-Key' => $station->api_key]);

        $response->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(base64_decode(self::PNG), $response->streamedContent());
    }

    #[DataProvider('clientNames')]
    public function test_stored_extension_comes_from_the_content(string $clientName, int $status): void
    {
        $station = Station::factory()->create();
        $visit   = Visit::factory()->for($station)->create();

        $this->upload($visit, $station, $clientName)->assertStatus($status);

        $this->assertCount($status === 201 ? 1 : 0, Storage::disk('local')->allFiles());

        foreach (Storage::disk('local')->allFiles() as $path) {
            $this->assertStringEndsWith('.png', $path);
        }
    }

    public static function clientNames(): array
    {
        return [
            ['a.jpg', 201], ['a.html', 201], ['a.pht', 201], ['a.phps', 201],
            ['a.php.png', 201], ['noextension', 201], ['a.php', 422],
        ];
    }

    public function test_non_image_content_is_rejected(): void
    {
        $station = Station::factory()->create();
        $visit   = Visit::factory()->for($station)->create();

        $this->upload($visit, $station, 'shell.png', '<?php echo 1;')->assertStatus(422);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_replacing_an_image_removes_the_old_file(): void
    {
        $station = Station::factory()->create();
        $visit   = Visit::factory()->for($station)->create();

        $this->upload($visit, $station, 'one.png')->assertCreated();
        $this->upload($visit, $station, 'two.png')->assertCreated();

        $this->assertSame(1, VisitImage::count());
        $this->assertSame([VisitImage::first()->file_path], Storage::disk('local')->allFiles());
    }

    public function test_foreign_station_cannot_upload(): void
    {
        $visit = Visit::factory()->create();

        $this->upload($visit, Station::factory()->create(), 'a.png')
            ->assertStatus(403)
            ->assertJsonPath('code', 'VISIT_FOREIGN_STATION');
    }
}
