<?php

namespace Tests\Feature;

use App\Course;
use App\Services\Canvas\CanvasLtiServices;

/**
 * Canvas's LTI services (Names and Roles, gradebook columns, scores) for tests: no network.
 */
class FakeCanvasLtiServices extends CanvasLtiServices
{
    /** @var array Names and Roles members */
    public $members = [];
    /** @var array gradebook columns */
    public $line_items = [];
    /** @var array [line item url, score] posted */
    public $posted = [];
    /** @var array Canvas's answer to a posted score */
    public $answer = ['resultUrl' => 'https://canvas.example.edu/results/1'];

    public function members(Course $course): array
    {
        return $this->members;
    }

    public function lineItems(Course $course): array
    {
        return $this->line_items;
    }

    public function postScore(Course $course, string $line_item_url, array $score): array
    {
        $this->posted[] = [$line_item_url, $score];
        return $this->answer;
    }
}
