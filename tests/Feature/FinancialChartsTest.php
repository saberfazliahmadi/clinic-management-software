<?php
namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FinancialChartsTest extends TestCase
{
    /**
     * A chart without its canvas stops the scripts of the page with "reading 'length'".
     */
    #[DataProvider('pages')]
    public function test_only_the_charts_that_are_on_the_page_are_started(string $address , array $charts)
    {
        $this->actingAs($this->createClinicOwner());

        $page = $this->get($address)->assertOk()->getContent();

        preg_match_all('/<canvas id="(\w+)"/' , $page , $canvases);
        preg_match_all('/document\.getElementById\("(\w+)"\);\s*var lineChart = new Chart\(/' , $page , $started);
        $this->assertEqualsCanonicalizing($charts , $canvases[1]);
        $this->assertEqualsCanonicalizing($charts , $started[1]);
        $this->assertSame(count($charts) , substr_count($page , 'new Chart('));
    }

    public static function pages(): array
    {
        return [
            'before a report is made'     => [ '/financial' , [] ] ,
            'report without transactions' => [ '/financial/show?financial_report_from_date=2000-01-01&financial_report_to_date=2100-01-01&financial_transaction_child_dr_related_name=&financial_transaction_title=' , [ 'lineChartpaid' , 'lineChartreceive' ] ] ,
        ];
    }
}
