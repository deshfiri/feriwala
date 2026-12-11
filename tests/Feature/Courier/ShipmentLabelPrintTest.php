<?php

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Courier\Actions\CreateShipmentFromAllocations;
use App\Domain\Courier\Actions\IssueShipmentLabel;
use App\Domain\Courier\Actions\ReissueShipmentLabel;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Models\ShipmentLabel;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Website\Actions\ManageWebsiteBranding;
use App\Support\Barcode\Code128;
use App\Support\Barcode\QrCode;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * The printed label: what it shows, at what size, and to whom. Rendered from
 * the frozen snapshot through the real routes.
 */

require_once __DIR__.'/ShipmentLabelFixtures.php';

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('private');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->staff = testPlatformStaff(PlatformRole::CourierManager);
    shipmentLabelEnableSteadfast();

    $this->warehouse = shipmentLabelWarehouse();
    $this->site = shipmentLabelStorefront();
    $this->order = shipmentLabelOrder($this->site);
    shipmentLabelLine($this->order, $this->warehouse);
});

function shipmentLabelPrint(Shipment $shipment, string $size = '3x4', ?object $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->staff)->get(route('admin.shipments.label.show', [$shipment->public_id, 'size' => $size]));
}

/**
 * A tiny real PNG, as a Storefront would upload it.
 */
function shipmentLabelLogoUpload(string $colour = 'red'): UploadedFile
{
    $image = imagecreatetruecolor(40, 20);
    imagefill($image, 0, 0, $colour === 'red' ? imagecolorallocate($image, 200, 0, 0) : imagecolorallocate($image, 0, 0, 200));
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent("logo-{$colour}.png", (string) ob_get_clean());
}

describe('layout', function () {
    it('sets an exact 3in × 3in page with no margin for the 3×3 label', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment, '3x3')->assertOk()
            ->assertSee('size: 3in 3in;', false)
            ->assertSee('margin: 0;', false)
            ->assertSee('width: 3in;', false)
            ->assertSee('height: 3in;', false)
            ->assertSee('data-size="3x3"', false);
    });

    it('sets an exact 3in × 4in page with no margin for the 3×4 label', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment, '3x4')->assertOk()
            ->assertSee('size: 3in 4in;', false)
            ->assertSee('height: 4in;', false)
            ->assertSee('data-size="3x4"', false);
    });

    it('heads the label with the courier\'s logo, and ends it "Powered by" with the Banij logo and the print time, at both sizes', function (string $size) {
        $this->travelTo(now()->setTimezone(config('app.timezone'))->setDate(2026, 11, 4)->setTime(10, 45));
        $shipment = shipmentLabelBook($this->order);

        $html = shipmentLabelPrint($shipment, $size)->assertOk()->getContent();
        preg_match('/<footer class="footer" data-field="footer">(.*?)<\/footer>/s', $html, $footer);

        preg_match('/<div class="head__courier" data-field="courier">(.*?)<\/div>/s', $html, $courier);

        expect($footer[1])->toContain('data-field="managed-by">Powered by <img class="footer__logo mono-img" src="data:image/png;base64,')
            ->and($footer[1])->toContain('alt="'.config('app.name').'"')
            ->and($footer[1])->toContain('Printed 04/11/26 10:45am')
            // The courier is its logo at the top, not a name in the footer.
            ->and($courier[1])->toMatch('/src="data:image\/(png|svg\+xml);base64,/')
            ->and($courier[1])->toContain('alt="Steadfast')
            ->and(strrpos($html, 'data-field="managed-by"'))->toBeGreaterThan(strrpos($html, 'data-field="payment"'));
    })->with(['3x3', '3x4']);

    it('is black on white only: no accent colour, tint or shadow from the Storefront', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('#c2410c')
            ->assertDontSee('--accent', false)
            ->assertDontSee('box-shadow', false);
    });

    it('contains only the label: no application shell, script bundle or navigation', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('data-page=', false)
            ->assertDontSee('/build/', false)
            ->assertDontSee('<nav', false)
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $headers = shipmentLabelPrint($shipment)->headers;
        expect($headers->get('Cache-Control'))->toContain('no-store')
            ->and($headers->get('X-Robots-Tag'))->toContain('noindex');
    });

    it('starts a long address smaller, and never clamps or ellipsises it', function () {
        $address = str_repeat('Flat 7B, Shanti Niketan Tower, Plot 1023, Road 44, ', 4);
        $order = shipmentLabelOrder($this->site, ['shipping_address' => [
            'line1' => $address, 'area' => 'Gulshan 2', 'city' => 'Dhaka', 'district' => 'Dhaka', 'postcode' => '1212',
        ]]);
        shipmentLabelLine($order, $this->warehouse);
        $shipment = shipmentLabelManual($order);

        $html = shipmentLabelPrint($shipment, '3x3')->assertOk()->getContent();
        preg_match('/\.recipient__address \{[^}]*\}/', $html, $rule);

        expect($html)->toContain('fit-1 fit-2"')
            ->and($html)->toContain('data-fit="2"')
            // The whole address is in the page, and its rule cuts nothing off.
            ->and($html)->toContain(trim($address).', Gulshan 2')
            ->and($rule[0])->not->toContain('line-clamp')
            ->and($rule[0])->not->toContain('ellipsis');
    });

    it('fits each label in the browser once its fonts have loaded, before printing', function () {
        $shipment = shipmentLabelBook($this->order);

        $html = $this->actingAs($this->staff)
            ->get(route('admin.shipments.label.show', [$shipment->public_id, 'size' => '3x3', 'autoprint' => 1]))
            ->assertOk()
            ->getContent();

        expect($html)->toContain("label.classList.add('fit-' + level)")
            ->and(strpos($html, 'window.print()'))->toBeGreaterThan(strpos($html, 'document.fonts.ready'))
            ->and(shipmentLabelPrint($shipment, '3x3')->getContent())->not->toContain('window.print()');
    });
});

describe('content', function () {
    it('shows the recipient, COD, references, parcel summary, items and the warehouse return block', function () {
        $shipment = shipmentLabelBook($this->order);
        $line = $this->order->items()->first();

        shipmentLabelPrint($shipment)->assertOk()
            ->assertSee('Rupkotha Fashion')
            ->assertSee('Parcel 1 of 1')
            ->assertSee('Rahim Uddin')
            ->assertSee('01712345678')
            ->assertSee('House 12, Road 5, Block C, Mirpur 10')
            ->assertSee('data-field="area">Dhaka 1216</div>', false)
            ->assertSeeInOrder(['CASH ON DELIVERY', '৳1,250.00'])
            ->assertSee('data-field="invoice">'.$this->order->reference.'</b>', false)
            ->assertSee($this->order->storefront_order_reference)
            ->assertSee('data-field="consignment">1424107</dd>', false)
            ->assertSee('data-field="tracking">15BAEB8A</dd>', false)
            // Products by code only: never a title.
            ->assertSee('<span class="items__code">'.$line->sku.' ×2</span>', false)
            ->assertDontSee($line->product_name)
            ->assertSee('2 units')
            ->assertSee('Call before delivery')
            // No return address on the label.
            ->assertDontSee('data-field="return"', false)
            ->assertDontSee('12 Tejgaon Industrial Area');
    });

    it('puts the courier\'s logo, tracking and consignment ids on the order\'s invoice', function () {
        shipmentLabelBook($this->order);

        $html = (string) $this->actingAs(testPlatformStaff(PlatformRole::OrderManager))
            ->get(route('admin.orders.invoices.print', ['orders' => [$this->order->public_id]]))
            ->assertOk()
            ->getContent();

        preg_match('/<div class="sinv-card" data-field="courier">(.*?)<\/div>\s*<\/div>\s*<table/s', $html, $courier);

        expect($courier[1])->toMatch('/<img class="sinv-courier" src="data:image\/(png|svg\+xml);base64,/')
            ->and($courier[1])->toContain('15BAEB8A')
            ->and($courier[1])->toContain('1424107');
    });

    it('names the upazila, district and division under Area, each once', function () {
        $order = shipmentLabelOrder($this->site, ['shipping_address' => [
            'line1' => 'Dewan Bari Road', 'area' => 'Lichubagan', 'upazila' => 'Ulipur', 'district' => 'Kurigram', 'division' => 'Rangpur',
        ]]);
        shipmentLabelLine($order, $this->warehouse);
        $sameAsDistrict = shipmentLabelOrder($this->site, ['shipping_address' => [
            'line1' => 'Station Road', 'upazila' => 'Rangpur Sadar', 'city' => 'Rangpur', 'district' => 'Rangpur', 'division' => 'Rangpur',
        ]]);
        shipmentLabelLine($sameAsDistrict, $this->warehouse);

        shipmentLabelPrint(shipmentLabelManual($order))->assertOk()
            ->assertSee('data-field="address">Dewan Bari Road, Lichubagan</div>', false)
            ->assertSee('data-field="area">Ulipur, Kurigram, Rangpur</div>', false);
        shipmentLabelPrint(shipmentLabelManual($sameAsDistrict, tracking: 'MAN-0002'))->assertOk()
            ->assertSee('data-field="area">Rangpur Sadar, Rangpur</div>', false);
    });

    it('shows the recorded weight, and no weight row at all when none was recorded', function () {
        shipmentLabelPrint(shipmentLabelManual($this->order))->assertOk()
            ->assertSee('data-field="weight">· 1 KG</span>', false);

        $unweighed = shipmentLabelOrder($this->site);
        shipmentLabelLine($unweighed, $this->warehouse);
        $shipment = app(CreateShipmentFromAllocations::class)->handle(
            $unweighed, CourierProviderCode::Manual, Money::fromDecimal('80.00', Currency::BDT), [['weight' => null]],
            $this->staff, 'MAN-0002', Money::fromDecimal('1250.00', Currency::BDT),
        );

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('data-field="weight"', false)
            ->assertDontSee('KG</span>', false);
    });

    it('lists up to three product codes on 3 × 4, joined with "+", and counts the rest; 3 × 3 shows the first', function () {
        foreach (range(1, 3) as $extra) {
            shipmentLabelLine($this->order, $this->warehouse, quantity: 1);
        }
        $codes = $this->order->items()->orderBy('line_number')->pluck('sku');
        $names = $this->order->items()->orderBy('line_number')->pluck('product_name');
        $shipment = shipmentLabelManual($this->order);

        $detailed = shipmentLabelPrint($shipment, '3x4')->assertOk()->getContent();
        preg_match('/<span class="items__full">(.*?)<\/span>\s*<span class="items__summary">/s', $detailed, $full);

        expect($full[1])->toContain($codes[0].' ×2')
            ->and($full[1])->toContain('<span class="items__plus"> + </span><span class="items__code">'.$codes[1].'</span>')
            ->and($full[1])->toContain($codes[2])
            ->and($full[1])->not->toContain($codes[3])
            ->and($full[1])->toContain('+1 more')
            ->and($detailed)->not->toContain($names[0])
            ->and($detailed)->toContain('5 units');

        $compact = shipmentLabelPrint($shipment, '3x3')->assertOk()->getContent();
        preg_match('/<span class="items__full">(.*?)<\/span>\s*<span class="items__summary">/s', $compact, $condensed);

        expect($condensed[1])->toContain($codes[0].' ×2')
            ->and($condensed[1])->not->toContain($codes[1])
            ->and($condensed[1])->toContain('+3 more');
    });

    it('draws a QR code of the order id in whole 203 DPI dots', function (string $size) {
        $shipment = shipmentLabelBook($this->order);
        $html = shipmentLabelPrint($shipment, $size)->assertOk()->getContent();

        preg_match('/data-field="qr" data-value="([^"]+)"[^>]*>\s*<svg[^>]* width="([\d.]+)in" height="([\d.]+)in" viewBox="0 0 (\d+) (\d+)"[^>]*>.*?<path d="([^"]+)"/s', $html, $qr);
        [, $value, $width, $height, $modules] = $qr;
        $dots = (float) $width * Code128::PRINTER_DPI / (int) $modules;
        $reference = $this->order->reference;
        $dark = collect(QrCode::matrix($reference))->flatten()->filter()->count();

        expect($value)->toBe($reference)
            ->and($width)->toBe($height)
            ->and((int) $modules)->toBe(count(QrCode::matrix($reference)) + 2 * QrCode::QUIET_ZONE)
            ->and(abs($dots - round($dots)))->toBeLessThan(0.01)
            ->and((int) round($dots))->toBeGreaterThanOrEqual(QrCode::MIN_MODULE_DOTS)
            // One square per dark module of the symbol the encoder produced.
            ->and(substr_count($qr[6], 'h1v1h-1z'))->toBe($dark);
    })->with(['3x3', '3x4']);

    it('never shows a unit price, cost or platform figure next to the items', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('625.00')
            ->assertDontSee('400.00')
            ->assertDontSee('৳500.00');
    });

    it('never shows the Storefront contact address, the Partner, the email or a figure of the platform\'s', function () {
        $shipment = shipmentLabelBook($this->order);
        $partner = $this->site->businessAccount;

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('STOREFRONT-CONTACT-ADDRESS')
            ->assertDontSee('Internal stock note')
            ->assertDontSee('rahim.private@example.test')
            ->assertDontSee('store@example.test')
            ->assertDontSee($partner->name)
            ->assertDontSee('400.00')
            ->assertDontSee('500.00')
            ->assertDontSee('80.00');
    });

    it('says PAID / PREPAID with nothing due on a prepaid parcel, and the amount on a COD one', function () {
        $paid = shipmentLabelOrder($this->site, ['paid_at' => now()]);
        shipmentLabelLine($paid, $this->warehouse);

        shipmentLabelPrint(shipmentLabelManual($paid, cod: null))->assertOk()
            ->assertSeeInOrder(['PAID / PREPAID', '৳0.00 DUE'])
            ->assertDontSee('CASH ON DELIVERY');

        shipmentLabelPrint(shipmentLabelManual($this->order, cod: '1250.00', tracking: 'MAN-0002'))->assertOk()
            ->assertSee('<span class="payment__caption">CASH ON DELIVERY</span>', false)
            ->assertSee('<span class="payment__amount">৳1,250.00</span>', false)
            ->assertDontSee('PAID / PREPAID');
    });

    it('encodes the courier\'s consignment id, and says it in text beneath', function () {
        $shipment = shipmentLabelBook($this->order);
        $html = shipmentLabelPrint($shipment)->assertOk()->getContent();

        expect($html)->toContain('data-field="barcode" data-value="1424107"')
            ->and($html)->toContain('<div class="barcode__value">1424107</div>');

        // The bars drawn are exactly Code 128's for that value: every bar's
        // x-offset and width, in order, from the start symbol to the stop.
        // The barcode's own bars, not the print panel's icon.
        preg_match('/data-field="barcode"[^>]*>\s*<svg[^>]*>.*?<path d="([^"]+)"/s', $html, $path);
        preg_match_all('/M(\d+) 0h(\d+)/', $path[1], $bars, PREG_SET_ORDER);

        $expected = [];
        $x = Code128::QUIET_ZONE;
        foreach (Code128::widths('1424107') as $index => $width) {
            if ($index % 2 === 0) {
                $expected[] = [$x, $width];
            }
            $x += $width;
        }

        expect(array_map(fn ($bar) => [(int) $bar[1], (int) $bar[2]], $bars))->toBe($expected)
            // Start B, the eight characters (ASCII - 32), and the weighted
            // modulo-103 check worked by hand: 1218 mod 103 = 85.
            ->and(Code128::symbols('15BAEB8A'))->toBe([104, 17, 21, 34, 33, 37, 34, 24, 33, 85]);
    });

    it('falls back to the consignment id when there is no tracking code', function () {
        $shipment = shipmentLabelBook($this->order, '1424107', '');

        expect(ShipmentLabel::query()->sole()->barcode_value)->toBe('1424107');
        shipmentLabelPrint($shipment)->assertOk()->assertSee('data-value="1424107"', false);
    });

    it('gives a courier\'s consignment id and a different tracking code a box each', function () {
        $html = shipmentLabelPrint(shipmentLabelBook($this->order))->assertOk()->getContent();

        expect($html)->toContain('data-field="consignment">1424107</dd>')
            ->and($html)->toContain('data-field="tracking">15BAEB8A</dd>')
            ->and($html)->not->toContain('class="ids__boxes ids__boxes--one"');
    });

    it('says one number once when it is both (as Pathao and Carrybee give)', function () {
        $html = shipmentLabelPrint(shipmentLabelBook($this->order, '1424999', '1424999'))->assertOk()->getContent();

        expect($html)->toContain('Consignment / Tracking ID')
            ->and(substr_count($html, 'data-field="consignment">1424999</dd>'))->toBe(1)
            ->and($html)->not->toContain('data-field="tracking"')
            ->and($html)->toContain('class="ids__boxes ids__boxes--one"');
    });

    it('shows only the tracking id, and draws it, when that is all the courier gives (as RedX)', function () {
        $html = shipmentLabelPrint(shipmentLabelManual($this->order, tracking: 'MAN-0009'))->assertOk()->getContent();

        expect($html)->toContain('data-field="tracking">MAN-0009</dd>')
            ->and($html)->toContain('data-field="barcode" data-value="MAN-0009"')
            ->and($html)->toContain('class="ids__boxes ids__boxes--one"');
    });

    it('renders a Bangla name and address intact, with the Bangla face available', function () {
        $order = shipmentLabelOrder($this->site, [
            'customer' => ['name' => 'মোঃ রহিম উদ্দিন', 'mobile' => '+8801712345678'],
            'shipping_address' => ['line1' => 'বাড়ি ১২, রোড ৫, ব্লক সি', 'area' => 'মিরপুর ১০', 'district' => 'ঢাকা', 'postcode' => '১২১৬'],
        ]);
        shipmentLabelLine($order, $this->warehouse);

        shipmentLabelPrint(shipmentLabelManual($order))->assertOk()
            ->assertSee('মোঃ রহিম উদ্দিন')
            ->assertSee('বাড়ি ১২, রোড ৫, ব্লক সি')
            ->assertSee('মিরপুর ১০')
            ->assertSee("font-family: 'Li Ador Noirrit'", false);
    });

    it('prints every value escaped', function () {
        $order = shipmentLabelOrder($this->site, ['customer' => ['name' => '<script>alert(1)</script>', 'mobile' => '+8801712345678']]);
        shipmentLabelLine($order, $this->warehouse);

        shipmentLabelPrint(shipmentLabelManual($order))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    });
});

describe('branding', function () {
    it('uses the order\'s own Storefront logo and name', function () {
        app(ManageWebsiteBranding::class)->putImage($this->site, $this->site->businessAccount->owner, 'logo', shipmentLabelLogoUpload('red'));
        $shipment = shipmentLabelManual($this->order);

        $html = shipmentLabelPrint($shipment)->assertOk()->getContent();

        expect($html)->toContain('class="head__logo mono-img" src="data:image/png;base64,')
            ->and($html)->toContain('alt="Rupkotha Fashion"')
            ->and($html)->toContain('data-field="store-name">Rupkotha Fashion</div>');
    });

    it('brands a wholesale order\'s label as Banij\'s own: Banij\'s name and logo, no "Powered by"', function () {
        config(['company.phone' => '09600000000']);
        $order = shipmentLabelOrder($this->site, [
            'source' => OrderSource::ManualEntry,
            'website_id' => null,
            'website_customer_id' => null,
            'storefront_order_reference' => null,
        ]);
        shipmentLabelLine($order, $this->warehouse);
        // Written straight to the table: this is about the label, not the dispatch gate.
        $shipment = shipmentLabelExtraParcel($order, $this->warehouse, 'MAN-WHOLESALE-1', '1250.00');
        app(IssueShipmentLabel::class)->handle($shipment, $this->staff);

        $label = $shipment->refresh()->currentLabel;

        expect($label)->not->toBeNull()
            ->and($label->website_id)->toBeNull()
            ->and($label->isBanijBranded())->toBeTrue()
            ->and($label->store_name)->toBe(config('app.name'))
            ->and($label->store_phone)->toBe('09600000000')
            ->and($label->store_logo_path)->not->toBeNull();

        shipmentLabelPrint($shipment)->assertOk()
            ->assertSee('data-field="store-name">'.config('app.name').'</div>', false)
            ->assertSee('<img class="head__logo mono-img" src="data:image/png;base64,', false)
            ->assertDontSee('Rupkotha Fashion')
            ->assertDontSee('data-field="managed-by"', false);
    });

    it('shows the Store name clearly, and no logo image, when there is no logo', function () {
        $shipment = shipmentLabelManual($this->order);

        shipmentLabelPrint($shipment)->assertOk()
            ->assertDontSee('class="head__logo', false)
            ->assertSee('data-field="store-name">Rupkotha Fashion</div>', false);
    });

    it('reprints the frozen branding after the Storefront changes its logo and name', function () {
        $owner = $this->site->businessAccount->owner;
        app(ManageWebsiteBranding::class)->putImage($this->site, $owner, 'logo', shipmentLabelLogoUpload('red'));
        $shipment = shipmentLabelManual($this->order);
        $before = shipmentLabelPrint($shipment)->getContent();
        preg_match('/src="(data:image\/png;base64,[^"]+)"/', $before, $logo);

        // Replacing the logo deletes the old file; renaming changes the live record.
        app(ManageWebsiteBranding::class)->putImage($this->site->refresh(), $owner, 'logo', shipmentLabelLogoUpload('blue'));
        app(ManageWebsiteBranding::class)->update($this->site->refresh(), $owner, ['name' => 'Renamed Boutique']);

        shipmentLabelPrint($shipment)->assertOk()
            ->assertSee('Rupkotha Fashion')
            ->assertDontSee('Renamed Boutique')
            ->assertSee($logo[1], false);
    });

    it('keeps each Storefront\'s branding to its own labels in a batch', function () {
        $first = shipmentLabelManual($this->order);
        $otherSite = shipmentLabelStorefront(overrides: ['name' => 'Nokshi Crafts', 'contact_phone' => '01922222222']);
        $otherOrder = shipmentLabelOrder($otherSite);
        shipmentLabelLine($otherOrder, $this->warehouse);
        $second = shipmentLabelManual($otherOrder, tracking: 'MAN-0002');

        $html = $this->actingAs($this->staff)
            ->get(route('admin.shipment-labels.batch', ['shipments' => [$second->public_id, $first->public_id], 'size' => '3x3']))
            ->assertOk()
            ->getContent();

        preg_match_all('/<section\s+class="label[^"]*".*?<\/section>/s', $html, $pages);

        expect($pages[0])->toHaveCount(2);

        $byStore = collect($pages[0])->mapWithKeys(fn (string $page) => [
            str_contains($page, 'Rupkotha Fashion') ? 'rupkotha' : 'nokshi' => $page,
        ]);

        expect($byStore['rupkotha'])->toContain('MAN-0001')->not->toContain('Nokshi Crafts')->not->toContain('01922222222')
            ->and($byStore['nokshi'])->toContain('MAN-0002')->not->toContain('Rupkotha Fashion')->not->toContain('01911111111');
    });
});

describe('versions', function () {
    it('marks a corrected label in its footer and still reprints the version it replaced as issued', function () {
        $shipment = shipmentLabelManual($this->order);
        $this->warehouse->forceFill(['name' => 'Banij Tejgaon Hub (North gate)'])->save();
        app(ReissueShipmentLabel::class)->handle($shipment, $this->staff, 'Gate moved');

        shipmentLabelPrint($shipment)->assertOk()
            ->assertSee('Corrected v2');

        $this->actingAs($this->staff)
            ->get(route('admin.shipments.label.show', [$shipment->public_id, 'size' => '3x4', 'version' => 1]))
            ->assertOk()
            ->assertDontSee('Corrected v');
    });
});

describe('several parcels', function () {
    it('prints "Parcel 2 of 2" with that parcel\'s own warehouse', function () {
        shipmentLabelManual($this->order);
        $chattogram = shipmentLabelWarehouse(['name' => 'Banij Chattogram Hub', 'return_address_line' => '7 Agrabad C/A', 'return_district' => 'Chattogram']);
        $second = shipmentLabelExtraParcel($this->order, $chattogram, 'MAN-0002');
        app(IssueShipmentLabel::class)->handle($second, $this->staff);

        shipmentLabelPrint($second)->assertOk()
            ->assertSee('Parcel 2 of 2')
            ->assertSee('data-field="tracking">MAN-0002</dd>', false);
    });
});

describe('access', function () {
    it('lets the owning Partner print their own parcel', function () {
        $shipment = shipmentLabelBook($this->order);

        $this->actingAs($this->site->businessAccount->owner)
            ->get(route('store-orders.shipments.label', [$this->order->public_id, $shipment->public_id, 'size' => '3x3']))
            ->assertOk()
            ->assertSee('Rupkotha Fashion');
    });

    it('refuses another Partner with 403', function () {
        $shipment = shipmentLabelBook($this->order);
        $stranger = shipmentLabelStorefront(overrides: ['name' => 'Stranger Store'])->businessAccount->owner;

        $this->actingAs($stranger)
            ->get(route('store-orders.shipments.label', [$this->order->public_id, $shipment->public_id]))
            ->assertForbidden();
    });

    it('refuses a Partner pairing their own order with another order\'s shipment', function () {
        $shipment = shipmentLabelBook($this->order);
        $ownOrder = shipmentLabelOrder(shipmentLabelStorefront(overrides: ['name' => 'Own Store']));

        $this->actingAs($ownOrder->businessAccount->owner)
            ->get(route('store-orders.shipments.label', [$ownOrder->public_id, $shipment->public_id]))
            ->assertForbidden();
    });

    it('refuses a Partner the staff print route', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment, as: $this->site->businessAccount->owner)->assertForbidden();
    });

    it('lets staff who may see shipments print', function () {
        $shipment = shipmentLabelBook($this->order);
        $viewer = testPlatformStaff(PlatformRole::ContentManager);
        $viewer->givePermissionTo(PermissionCatalogue::name(PermissionModule::Courier, PermissionAction::View));

        shipmentLabelPrint($shipment, as: $viewer)->assertOk();
    });

    it('refuses staff who may not see shipments', function () {
        $shipment = shipmentLabelBook($this->order);

        shipmentLabelPrint($shipment, as: testPlatformStaff(PlatformRole::ContentManager))->assertForbidden();
        $this->actingAs(testPlatformStaff(PlatformRole::ContentManager))
            ->get(route('admin.shipment-labels.batch', ['shipments' => [$shipment->public_id]]))
            ->assertForbidden();
    });

    it('lets only shipment managers issue or correct, and demands a reason to correct', function () {
        $shipment = shipmentLabelBook($this->order);
        $viewer = testPlatformStaff(PlatformRole::ContentManager);
        $viewer->givePermissionTo(PermissionCatalogue::name(PermissionModule::Courier, PermissionAction::View));

        $this->actingAs($viewer)->post(route('admin.shipments.label.store', $shipment->public_id))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.shipments.label.reissue', $shipment->public_id), ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->staff)->post(route('admin.shipments.label.reissue', $shipment->public_id), [])
            ->assertInvalid(['reason']);
    });

    it('shows the Partner only their ready parcels, never a blocker\'s detail', function () {
        $shipment = shipmentLabelBook($this->order);

        $this->actingAs($this->site->businessAccount->owner)
            ->get(route('store-orders.show', $this->order->public_id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('shipping_labels.0.shipment', $shipment->public_id)
                ->where('shipping_labels.0.ready', true)
                ->missing('shipping_labels.0.message')
                ->missing('shipping_labels.0.warehouse'));
    });
});
