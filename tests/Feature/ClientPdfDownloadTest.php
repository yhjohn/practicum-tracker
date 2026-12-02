<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Models\Consent;
use App\Models\IndividualCounsellingLog;
use App\Models\Intake;
use App\Models\IntakeV2;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ClientPdfDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_download_consent_pdf_action_is_hidden_until_consent_is_submitted(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        Consent::factory()->for($client)->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->assertActionHidden('downloadConsentPdf');
    }

    public function test_download_consent_pdf_action_is_visible_and_callable_once_submitted(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        Consent::factory()->for($client)->submitted()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->assertActionVisible('downloadConsentPdf')
            ->callAction('downloadConsentPdf')
            ->assertHasNoActionErrors();
    }

    public function test_download_intake_pdf_action_is_hidden_until_an_intake_is_submitted(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        Intake::factory()->for($client)->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->assertActionHidden('downloadIntakePdf');
    }

    public function test_download_intake_pdf_action_is_visible_and_callable_for_the_submitted_intake(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        Intake::factory()->for($client)->submitted()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->assertActionVisible('downloadIntakePdf')
            ->callAction('downloadIntakePdf')
            ->assertHasNoActionErrors();
    }

    public function test_consent_pdf_template_renders_the_signature_image(): void
    {
        $consent = Consent::factory()->submitted()->create();

        $pdf = Pdf::loadView('pdf.consent', ['consent' => $consent])->output();

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_consent_pdf_template_shows_the_client_name(): void
    {
        $consent = Consent::factory()->submitted()->create(['full_name' => 'Jane Client']);

        $html = view('pdf.consent', ['consent' => $consent])->render();

        $this->assertMatchesRegularExpression('/Client name<\/td>\s*<td>Jane Client<\/td>/', $html);
    }

    public function test_intake_pdf_template_renders_the_signature_image(): void
    {
        $intake = Intake::factory()->submitted()->create();

        $pdf = Pdf::loadView('pdf.intake', ['intake' => $intake])->output();

        $this->assertStringStartsWith('%PDF', $pdf);
    }

    public function test_intake_v2_pdf_template_renders_address_and_signature(): void
    {
        $intake = IntakeV2::factory()->submitted()->create(['address' => '1 Jalan Test']);

        $html = view('pdf.intake-v2', ['intake' => $intake])->render();

        $this->assertStringContainsString('1 Jalan Test', $html);
        $this->assertStringContainsString($intake->signature, $html);
        $this->assertStringStartsWith('%PDF', Pdf::loadView('pdf.intake-v2', ['intake' => $intake])->output());
    }

    public function test_intake_pdfs_fall_back_to_the_consent_signature_when_the_intake_is_unsigned(): void
    {
        $client = Client::factory()->create();
        $consent = Consent::factory()->for($client)->submitted()->create([
            'signature' => 'data:image/png;base64,consent-signature',
            'signature_date' => '2026-09-16',
        ]);

        foreach ([
            'pdf.intake' => Intake::factory()->for($client)->submitted()->create(['signature' => null]),
            'pdf.intake-v2' => IntakeV2::factory()->for($client)->submitted()->create(['signature' => null]),
        ] as $view => $intake) {
            $html = view($view, ['intake' => $intake])->render();

            $this->assertStringContainsString($consent->signature, $html);
            $this->assertStringContainsString('Signature taken from consent form signed 16 Sep 2026', $html);
        }
    }

    public function test_intake_pdf_prefers_its_own_signature_over_the_consent_signature(): void
    {
        $client = Client::factory()->create();
        Consent::factory()->for($client)->submitted()->create(['signature' => 'data:image/png;base64,consent-signature']);
        $intake = IntakeV2::factory()->for($client)->submitted()->create();

        $html = view('pdf.intake-v2', ['intake' => $intake])->render();

        $this->assertStringContainsString($intake->signature, $html);
        $this->assertStringNotContainsString('consent-signature', $html);
        $this->assertStringNotContainsString('Signature taken from consent form', $html);
    }

    public function test_intake_pdf_shows_not_signed_without_any_signature(): void
    {
        $intake = IntakeV2::factory()->submitted()->create(['signature' => null]);

        $html = view('pdf.intake-v2', ['intake' => $intake])->render();

        $this->assertStringContainsString('Not signed', $html);
    }

    public function test_download_all_session_reports_is_hidden_without_logs(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->assertActionHidden('downloadAllSessionReports');
    }

    public function test_download_all_session_reports_zips_every_session_docx(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['client_code' => 'J01']);

        foreach ([1, 2, 2] as $sessionNumber) {
            IndividualCounsellingLog::create(['client_id' => $client->id, 'session_date' => '2026-09-17', 'session_number' => $sessionNumber]);
        }

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('downloadAllSessionReports')
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('session-reports-J01.zip');

        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path("exports/session-reports-{$client->id}.zip"));

        $this->assertSame(3, $zip->numFiles);
        $this->assertNotFalse($zip->locateName('individual-counselling-report-v2-J01 SESSION 1.docx'));
        $this->assertNotFalse($zip->locateName('individual-counselling-report-v2-J01 SESSION 2.docx'));
    }

    public function test_clients_table_downloads_all_session_reports_for_clients_with_logs(): void
    {
        $this->actingAs(User::factory()->create());
        $withLogs = Client::factory()->create(['client_code' => 'J01']);
        $withoutLogs = Client::factory()->create();
        IndividualCounsellingLog::create(['client_id' => $withLogs->id, 'session_date' => '2026-09-17', 'session_number' => 1]);

        Livewire::test(ListClients::class)
            ->assertActionHidden(TestAction::make('downloadAllSessionReports')->table($withoutLogs))
            ->assertActionVisible(TestAction::make('downloadAllSessionReports')->table($withLogs))
            ->callAction(TestAction::make('downloadAllSessionReports')->table($withLogs))
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('session-reports-J01.zip');
    }
}
