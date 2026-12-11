<?php

namespace App\Http\Requests;

use App\Models\Machine;
use App\Models\ProductionRecord;
use App\Support\Shift;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductionRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['shift' => Shift::normalize($this->input('shift'))]);
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'shift' => ['required', Rule::in(array_keys(Shift::all()))],
            'machine' => ['required', 'string', Rule::exists('machines', 'name')],
            'partNumber' => ['required', 'string', 'max:100'],
            'startTime' => ['required', 'date_format:H:i'],
            'endTime' => ['required', 'date_format:H:i'],
            'counterStart' => ['nullable', 'integer', 'min:0'],
            'counterEnd' => ['nullable', 'integer', 'min:0', 'gte:counterStart'],
            'rpm' => ['nullable', 'numeric', 'gte:0'],
            'output' => ['required', 'integer', 'min:1'],
            'pic' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'partNumber.required' => 'Mesin belum memiliki Part Number. Periksa Master Production terlebih dahulu.',
            'output.integer' => 'Output harus berupa bilangan bulat lebih dari 0.',
            'date.before_or_equal' => 'Tanggal produksi tidak boleh di masa depan.',
            'output.min' => 'Output harus berupa bilangan bulat lebih dari 0.',
            'pic.required' => 'Nama PIC wajib diisi.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $shift = Shift::get((int) $this->input('shift'));
            // Jam tumpang tindih (14:00-15:00) milik Shift 1, jadi produksi Shift 2 mulai 15:00.
            $window = Shift::productionWindow((int) $this->input('shift'));
            $start = $this->input('startTime');
            $end = $this->input('endTime');

            if ($start >= $end || $start < $window['start'] || $end > $window['end']) {
                $message = "Waktu produksi harus berada dalam jadwal {$shift['name']}: {$window['start']} - {$window['end']}.";

                if ($window['start'] !== $shift['start']) {
                    $message .= " Jam {$shift['start']} - {$window['start']} adalah serah terima dan dicatat sebagai shift sebelumnya.";
                }

                $v->errors()->add('startTime', $message);

                return;
            }

            // Jam selesai tidak boleh melewati waktu sekarang (toleransi 5 menit) pada hari ini.
            if ($this->input('date') === now()->toDateString()
                && Shift::toMinutes($end) > Shift::toMinutes(now()->format('H:i')) + 5) {
                $v->errors()->add('endTime', 'Jam selesai tidak boleh lebih dari waktu sekarang.');

                return;
            }

            $machine = Machine::where('name', $this->input('machine'))->first();
            $ignoreId = $this->route('record')?->id;

            $overlap = ProductionRecord::query()
                ->whereDate('date', $this->input('date'))
                ->where('machine_id', $machine->id)
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('start_time', '<', $end . ':00')
                ->where('end_time', '>', $start . ':00')
                ->exists();

            if ($overlap) {
                $v->errors()->add(
                    'startTime',
                    'Periode produksi bertabrakan dengan catatan lain pada mesin dan tanggal yang sama.'
                );
            }
        });
    }
}