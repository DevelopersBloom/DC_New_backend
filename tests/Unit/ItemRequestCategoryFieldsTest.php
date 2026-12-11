<?php

namespace Tests\Unit;

use App\Http\Requests\ItemRequest;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * A10: gold and car items must carry their category's fields; the request only
 * sends category_id, so the category is looked up per item. car-purchase is not checked.
 */
class ItemRequestCategoryFieldsTest extends TestCase
{
    private array $cat = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        foreach (['gold', 'car', 'car-purchase'] as $name) {
            $c = new Category();
            $c->forceFill(['name' => $name, 'title' => $name])->save();
            $this->cat[$name] = $c->id;
        }
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function errors(array $items): array
    {
        $request = ItemRequest::create('/', 'POST', ['items' => $items]);
        $rules = $request->rules();
        unset($rules['items.*.category_id']); // exists:categories needs no checking here

        return Validator::make(['items' => $items], $rules)->errors()->toArray();
    }

    private function car(): array
    {
        return [
            'category_id' => $this->cat['car'], 'car_make' => 'Toyota', 'manufacture' => 2015, 'power' => '150',
            'license_plate' => '01AA001', 'color' => 'white', 'registration_certificate' => 'RC1',
            'identification_number' => 'VIN1', 'ownership_certificate' => 'OC1', 'issued_by' => 'Police',
            'date_of_issuance' => '2020-01-01',
        ];
    }

    public function test_complete_items_pass(): void
    {
        $this->assertSame([], $this->errors([
            ['category_id' => $this->cat['gold'], 'weight' => 10, 'clear_weight' => 9],
            $this->car(),
        ]));
    }

    public function test_gold_without_weights_is_refused(): void
    {
        $errors = $this->errors([['category_id' => $this->cat['gold']]]);
        $this->assertArrayHasKey('items.0.weight', $errors);
        $this->assertArrayHasKey('items.0.clear_weight', $errors);
    }

    public function test_car_missing_a_field_is_refused_per_item(): void
    {
        $car = $this->car();
        unset($car['license_plate']);
        $car['color'] = null;

        $errors = $this->errors([$this->car(), $car]);
        $this->assertSame(['items.1.license_plate', 'items.1.color'], array_keys($errors));
    }

    public function test_car_purchase_and_unknown_categories_need_nothing(): void
    {
        $this->assertSame([], $this->errors([
            ['category_id' => $this->cat['car-purchase']],
            ['category_id' => 99999999],
            ['category_id' => null],
        ]));
    }
}
