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

    /** The printed item table, one item a row (user, 19 Dec 2026): handwriting is left out, the table ends at Total. */
    public function test_the_rows_of_the_item_table_are_the_items(): void
    {
        $data = (new DeliveryOrderLayout)->parse([
            $this->line('ACME INDUSTRIES SDN BHD', 0.32, 0.06, 1.0, 0.025),
            $this->line('DELIVERY ORDER', 0.67, 0.157),
            $this->line('Ship To:', 0.315, 0.187),
            $this->line('Zed Receiver Enterprise', 0.315, 0.207),
            $this->line('D/O No.:', 0.607, 0.232),
            $this->line('DO-1001', 0.755, 0.232),
            // the heading row
            $this->line('No.', 0.06, 0.36),
            $this->line('Description', 0.12, 0.36),
            $this->line('Qty', 0.62, 0.36),
            $this->line('UOM', 0.72, 0.36),
            $this->line('Amount', 0.84, 0.36),
            // row 1, its description on two lines
            $this->line('1', 0.06, 0.39),
            $this->line('Test Carton Large', 0.12, 0.39),
            $this->line('10', 0.63, 0.39),
            $this->line('CTN', 0.72, 0.39),
            $this->line('100.00', 0.84, 0.39),
            $this->line('Blue colour', 0.12, 0.405),
            // row 2
            $this->line('2', 0.06, 0.43),
            $this->line('Test Pallet Wrap', 0.12, 0.43),
            $this->line('1,200', 0.63, 0.43),
            $this->line('PCS', 0.72, 0.43),
            // written by hand over the table: left out
            $this->line('Total=112', 0.20, 0.47, 0.71),
            // the end of the table
            $this->line('Total', 0.62, 0.52),
            $this->line('1210', 0.72, 0.52),
            $this->line('Received by', 0.12, 0.80),
        ]);

        $this->assertSame('table', $data['items_from']);
        $this->assertCount(2, $data['lines']);
        $this->assertSame(['Test Carton Large Blue colour', 10.0, 'CTN'], [$data['lines'][0]['item_name'], $data['lines'][0]['quantity'], $data['lines'][0]['uom']]);
        $this->assertSame(['Test Pallet Wrap', 1200.0, 'PCS'], [$data['lines'][1]['item_name'], $data['lines'][1]['quantity'], $data['lines'][1]['uom']]);
        $this->assertSame('DO-1001', $data['do_number']);
        // the box on the page is around the table (its heading row to its last row), not the handwriting
        [$x, $y, $w, $h] = $data['areas']['note'];
        $this->assertTrue($x < 0.07 && $y < 0.36 && $x + $w > 0.84 && $y + $h > 0.44 && $y + $h < 0.52);
    }

    public function test_a_table_without_quantities_gives_one_item_a_line_and_no_table_keeps_the_note(): void
    {
        $layout = new DeliveryOrderLayout;
        $items = $layout->tableItems([
            $this->line('Item', 0.10, 0.30),
            $this->line('Quantity', 0.70, 0.30),
            $this->line('Test Drum', 0.10, 0.33),
            $this->line('Test Bag', 0.10, 0.35),
        ]);
        $this->assertSame(['Test Drum', 'Test Bag'], array_column($items, 'item_name'));
        $this->assertSame([1.0, 1.0], array_column($items, 'quantity'));

        // no heading row: no table
        $this->assertSame([], $layout->tableItems([$this->line('Fully Syn 4L', 0.26, 0.40), $this->line('Total=112', 0.276, 0.579, 0.91)]));
    }

    /** Rows that stand close together, read a little higher or lower than their quantity (a real DO, 19 Dec 2026). */
    public function test_close_rows_keep_their_own_quantity(): void
    {
        $items = (new DeliveryOrderLayout)->tableItems([
            $this->line('QTY', 0.114, 0.362),
            $this->line('ITEM NO', 0.176, 0.363),
            $this->line('DESCRIPTION', 0.326, 0.364),
            $this->line('UNIT', 0.70, 0.362),
            $this->line('3', 0.126, 0.389),
            $this->line('Test Oil A 1L', 0.263, 0.389),
            $this->line('Ctn', 0.707, 0.386),
            // the description read a little above its quantity
            $this->line('Test Oil B 4L', 0.262, 0.399),
            $this->line('15', 0.123, 0.400),
            $this->line('Ctn', 0.707, 0.396),
            $this->line('845', 0.118, 0.411),
            $this->line('Test Sticker', 0.262, 0.411),
            $this->line('pcs', 0.705, 0.413),
            $this->line('MEMO:', 0.10, 0.673),
        ]);

        $this->assertSame([[3.0, 'Test Oil A 1L', 'Ctn'], [15.0, 'Test Oil B 4L', 'Ctn'], [845.0, 'Test Sticker', 'pcs']],
            array_map(fn (array $i) => [$i['quantity'], $i['item_name'], $i['uom']], $items));
    }
}
