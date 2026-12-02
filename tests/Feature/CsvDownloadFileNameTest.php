<?php

namespace Tests\Feature;

use App\Helpers\Helper;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Downloads such as Download Scores were named "Assignment.csv.csv" because callers added .csv and so did the helper.
 */
class CsvDownloadFileNameTest extends TestCase
{
    #[Test]
    public function a_download_name_ends_in_exactly_one_csv()
    {
        $this->assertEquals('Dumb assignment.csv', Helper::csvFileName('Dumb assignment'));
        $this->assertEquals('Dumb assignment.csv', Helper::csvFileName('Dumb assignment.csv'));
        $this->assertEquals('Dumb assignment.csv', Helper::csvFileName('Dumb assignment.CSV'));
        $this->assertEquals('roster-template.csv', Helper::csvFileName('roster-template.csv.csv'));
    }

    #[Test]
    public function csv_elsewhere_in_the_name_is_kept()
    {
        $this->assertEquals('csv practice.csv', Helper::csvFileName('csv practice'));
        $this->assertEquals('Week 3.csvx.csv', Helper::csvFileName('Week 3.csvx'));
    }
}
