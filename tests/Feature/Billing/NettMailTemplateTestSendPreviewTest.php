<?php

use App\Modules\Core\Models\User;
use App\Modules\Core\Settings\CompanySettings;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Nettsite\NettMail\Core\Domain\Templates\TemplateType;
use NettSite\NettMail\Models\Template;

it('renders the company logo in the template editor preview, not the literal tag', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('company/logo.png', 'png-bytes');

    $company = app(CompanySettings::class);
    $company->name = 'NettSite';
    $company->logo_path = 'company/logo.png';
    $company->save();

    $template = Template::create([
        'name' => 'Early Reminder',
        'type' => TemplateType::Transactional,
        'subject' => 'Reminder',
        'html' => '<p>Hi {{first_name}},</p><p>{{company_logo}}</p>',
    ]);

    $url = Storage::disk('public')->url('company/logo.png');

    Livewire::actingAs(User::factory()->create())
        ->test('nettmail::templates.show', ['template' => $template])
        ->assertSee('<img src="'.$url.'" alt="NettSite" style="max-height:60px;max-width:250px;border:0;">');
});
