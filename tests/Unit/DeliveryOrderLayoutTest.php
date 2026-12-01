<?php

namespace Tests\Unit;

use App\Domains\Integration\Services\DeliveryOrderLayout;
use PHPUnit\Framework\TestCase;

/**
 * Upload Delivery Order read with PaddleOCR (user, 2 Dec 2026): what is taken from the lines read and their places.
 * The layouts are the client's three samples, with made-up names.
 */
class DeliveryOrderLayoutTest extends TestCase
{
    /** A line as the reader gives it: text, left and top as fractions of the page, and how sure it is. */
    private function line(string $text, float $x, float $y, float $score = 1.0, float $height = 0.012): array
    {
        return ['text' => $text, 'score' => $score, 'box' => [$x, $y, $x + mb_strlen($text) * 0.008, $y + $height]];
    }

    public function test_bill_to_and_ship_to_side_by_side_with_a_handwritten_total(): void
    {
        $data = (new DeliveryOrderLayout)->parse([
            $this->line('ACME', 0.09, 0.04, 1.0, 0.03),
            $this->line('ACME INDUSTRIES SDN BHD', 0.32, 0.06, 1.0, 0.025),
            $this->line('G-6 Jalan Contoh 10/3, 47120 Puchong, Selangor', 0.32, 0.11),
            $this->line('DELIVERY ORDER', 0.67, 0.157),
            $this->line('Bill To:', 0.10, 0.187),
            $this->line('Ship To:', 0.315, 0.187),
            $this->line('Zed Trading Enterprise', 0.10, 0.208),
            $this->line('Zed Receiver Enterprise', 0.315, 0.207),
            $this->line('G12 Jalan Demo 2/22', 0.315, 0.218),
            $this->line('Taman Demo ,', 0.315, 0.230),
            $this->line('81100', 0.315, 0.241),
            $this->line('Johor Bahru', 0.315, 0.252),
            $this->line('Invoice No.:', 0.607, 0.232),
            $this->line('00001137', 0.755, 0.232),
            $this->line('Fax:', 0.313, 0.268),
            $this->line('Fully Syn 4L', 0.26, 0.40),
            // written by hand: read with less certainty
            $this->line('Total=112', 0.276, 0.579, 0.91),
            $this->line('(108 ctns', 0.52, 0.575, 0.66),
            $this->line('TOTAL', 0.69, 0.673),
            $this->line('RM0.00', 0.82, 0.673),
        ]);

        $this->assertSame('ACME INDUSTRIES SDN BHD', $data['customer_name']);
        // Ship To, not Bill To
        $this->assertSame('Zed Receiver Enterprise', $data['consignee_name']);
        $this->assertSame('G12 Jalan Demo 2/22, Taman Demo, 81100, Johor Bahru', $data['deliver_to_address']);
        $this->assertSame('00001137', $data['do_number']);
        $this->assertSame('112', $data['quantity']);
        $this->assertStringContainsString('Total=112', $data['note']);
        $this->assertSame(112.0, $data['lines'][0]['quantity']);
        // the box is around the handwriting
        [$x, $y, $w, $h] = $data['areas']['note'];
        $this->assertTrue($x < 0.276 && $y < 0.575 && $x + $w > 0.52 && $y + $h > 0.59);
    }

    public function test_ship_to_under_bill_to_with_several_name_lines(): void
    {
        $data = (new DeliveryOrderLayout)->parse([
            $this->line('ACME GE SDN BHD', 0.43, 0.06, 1.0, 0.02),
            $this->line('Delivery Order', 0.46, 0.148),
            $this->line('Bill To:', 0.115, 0.168),
            $this->line('OTHER ENGINEERING SDN BHD', 0.114, 0.179),
            $this->line('50400 Kuala Lumpur', 0.111, 0.209),
            $this->line('Delivery No:', 0.65, 0.183),
            $this->line('DO1132/ABC/26', 0.758, 0.181),
            $this->line('Ship To:', 0.108, 0.228),
            $this->line('Vessel 300', 0.108, 0.239),
            $this->line('Masters & Owners of Vessel 300', 0.109, 0.250),
            $this->line('c/o Demo Shipping Sdn Bhd', 0.109, 0.261),
            $this->line('No. 03-16, Jalan 15/1, 81750 Masai, Johor', 0.109, 0.273),
            $this->line('Mobile: +60 12 000 0000.', 0.11, 0.285),
            $this->line('Attention:', 0.112, 0.298),
            $this->line('1PLT', 0.42, 0.519, 0.95),
        ]);

        $this->assertSame('ACME GE SDN BHD', $data['customer_name']);
        $this->assertSame('Masters & Owners of Vessel 300', $data['consignee_name']);
        $this->assertSame('c/o Demo Shipping Sdn Bhd, No. 03-16, Jalan 15/1, 81750 Masai, Johor', $data['deliver_to_address']);
        $this->assertSame('+60 12 000 0000', $data['consignee_phone']);
        $this->assertSame('DO1132/ABC/26', $data['do_number']);
        $this->assertSame('1', $data['quantity']);
    }

    public function test_no_ship_to_label_the_party_under_the_title_and_no_note(): void
    {
        $layout = new DeliveryOrderLayout;
        $data = $layout->parse([
            $this->line('ACME HPL SDN BHD (1594296-W)', 0.068, 0.047, 0.99, 0.02),
            $this->line('40160 SHAH ALAM, SELANGOR.', 0.069, 0.085),
            $this->line('DELIVERY ORDER', 0.366, 0.128),
            $this->line('No. : 26 - 09161', 0.688, 0.126, 0.97),
            $this->line('W ACME SDN BHD', 0.079, 0.161),
            $this->line('D/O No.', 0.628, 0.160, 0.93),
            $this->line('-26-09161', 0.76, 0.162),
            $this->line('5, JALAN DEMO EMAS 6/4,', 0.08, 0.188),
            $this->line('81100 JOHOR BAHRU,', 0.08, 0.223),
            $this->line('JOHOR.', 0.078, 0.240),
            $this->line('TEL016-000 0000', 0.081, 0.279),
            $this->line('Item Code', 0.16, 0.324),
        ]);

        // the registration number is not part of the name
        $this->assertSame('ACME HPL SDN BHD', $data['customer_name']);
        $this->assertSame('W ACME SDN BHD', $data['consignee_name']);
        $this->assertSame('5, JALAN DEMO EMAS 6/4, 81100 JOHOR BAHRU, JOHOR', $data['deliver_to_address']);
        $this->assertSame('016-000 0000', $data['consignee_phone']);
        // "D/O No." before "No.", and without the stroke in front
        $this->assertSame('26-09161', $data['do_number']);
        // nothing written by hand was read: no goods, and the box waits in the middle of the page
        $this->assertSame('', $data['quantity']);
        $this->assertSame([], $data['lines']);
        $this->assertSame([0.15, 0.45, 0.7, 0.22], $data['areas']['note']);

        $this->assertSame('3', $layout->quantityIn('3 pallets door to door'));
        $this->assertSame('', $layout->quantityIn('door to door'));
    }
}
