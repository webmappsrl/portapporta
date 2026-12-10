<?php

namespace Tests\Feature\Nova;

use App\Models\CalendarItem;
use App\Models\TrashType;
use App\Models\UserType;
use App\Nova\Actions\CalendarItemAdvancedReplicateAction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Nova\Fields\ActionFields;
use Tests\Feature\Calendar\CreatesCalendars;
use Tests\Feature\V2\FeatureTestV2UtilsFunctions;
use Tests\TestCase;

/**
 * Replica di un CalendarItem su altri giorni della settimana, nello stesso calendario: condivide
 * con «Duplica calendario» la copia dei TrashType del pivot (oc:9119).
 */
class CalendarItemAdvancedReplicateActionTest extends TestCase
{
    use CreatesCalendars, DatabaseTransactions, FeatureTestV2UtilsFunctions;

    public function test_item_is_replicated_on_each_selected_day_with_its_trash_types(): void
    {
        $company = $this->createCompany();
        $calendar = $this->createCalendar($company, $this->createZone($company), UserType::factory()->create(['company_id' => $company->id]));
        $item = $this->createCalendarItems($calendar)->first();
        $trashTypeIds = TrashType::factory()->count(2)->create(['company_id' => $company->id])->pluck('id')->sort()->values()->all();
        $item->trashTypes()->attach($trashTypeIds);

        (new CalendarItemAdvancedReplicateAction($item->start_time, $item->stop_time))->handle(
            new ActionFields(collect(['day_of_week' => [3, 4], 'start_time' => '06:00', 'stop_time' => '09:00']), collect()),
            collect([$item->fresh()])
        );

        $copies = CalendarItem::with('trashTypes')->where('calendar_id', $calendar->id)->whereKeyNot($item->id)->orderBy('day_of_week')->get();
        $this->assertSame(['3', '4'], $copies->pluck('day_of_week')->map(fn ($day) => (string) $day)->all());
        foreach ($copies as $copy) {
            $this->assertSame('06:00', substr($copy->start_time, 0, 5));
            $this->assertSame('09:00', substr($copy->stop_time, 0, 5));
            $this->assertSame($item->frequency, $copy->frequency);
            $this->assertSame($trashTypeIds, $copy->trashTypes->pluck('id')->sort()->values()->all());
        }
    }
}
