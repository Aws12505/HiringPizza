<?php

namespace Database\Seeders;

use App\Models\DocumentTemplate;
use Illuminate\Database\Seeder;

/**
 * The three paperwork templates a new hire usually gets. Safe to run twice:
 * a template that already exists by name is left as it is.
 */
class HiringDocumentTemplateSeeder extends Seeder
{
    /** The standard templates, in the order the Paperwork stage sends them. */
    public const NAMES = ['Policies acknowledgement', 'Payroll details', 'ID upload'];

    public function run(): void
    {
        foreach ($this->templates() as $template) {
            DocumentTemplate::query()->firstOrCreate(['name' => $template['name']], $template);
        }
    }

    /**
     * @return array<int, array{name:string,body:string,fields:array<int,array<string,mixed>>}>
     */
    private function templates(): array
    {
        return [
            [
                'name' => 'Policies acknowledgement',
                'body' => '<h2>Policies acknowledgement</h2>'
                    .'<p>{{full_name}}, please read the employee handbook and the store policies before your first shift.</p>'
                    .'<p>[[field:read_handbook]] I have read and understood the employee handbook and agree to follow it.</p>'
                    .'<p>Initials: [[field:initials]]</p>'
                    .'<p>Signature: [[field:signature]]</p>'
                    .'<p>Date: [[field:signed_on]]</p>',
                'fields' => [
                    ['key' => 'read_handbook', 'label' => 'I have read the employee handbook', 'type' => 'checkbox', 'required' => true, 'prefill' => null],
                    ['key' => 'initials', 'label' => 'Initials', 'type' => 'initials', 'required' => true, 'prefill' => null],
                    ['key' => 'signature', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
                    ['key' => 'signed_on', 'label' => 'Date', 'type' => 'date', 'required' => true, 'prefill' => 'today'],
                ],
            ],
            [
                'name' => 'Payroll details',
                'body' => '<h2>Payroll details</h2>'
                    .'<p>Name: [[field:full_name]]</p>'
                    .'<p>Date of birth: [[field:date_of_birth]]</p>'
                    .'<p>Social security number: [[field:ssn]]</p>'
                    .'<p>Home address: [[field:address]]</p>'
                    .'<p>I confirm the details above are correct.</p>'
                    .'<p>Signature: [[field:signature]]</p>',
                'fields' => [
                    ['key' => 'full_name', 'label' => 'Full name', 'type' => 'text', 'required' => true, 'prefill' => 'full_name'],
                    ['key' => 'date_of_birth', 'label' => 'Date of birth', 'type' => 'date', 'required' => true, 'prefill' => null],
                    ['key' => 'ssn', 'label' => 'Social security number', 'type' => 'ssn', 'required' => true, 'prefill' => null],
                    ['key' => 'address', 'label' => 'Home address', 'type' => 'text', 'required' => true, 'prefill' => null],
                    ['key' => 'signature', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
                ],
            ],
            [
                'name' => 'ID upload',
                'body' => '<h2>ID upload</h2>'
                    .'<p>Please attach a clear photo of a government-issued photo ID.</p>'
                    .'<p>Photo ID: [[field:photo_id]]</p>'
                    .'<p>Signature: [[field:signature]]</p>',
                'fields' => [
                    ['key' => 'photo_id', 'label' => 'Photo ID', 'type' => 'upload', 'required' => true, 'prefill' => null],
                    ['key' => 'signature', 'label' => 'Signature', 'type' => 'signature', 'required' => true, 'prefill' => null],
                ],
            ],
        ];
    }
}
