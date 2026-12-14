<?php

namespace Database\Seeders;

use App\Models\LoanProduct;
use Illuminate\Database\Seeder;

/**
 * Canonical loan products with their FYNN-ON `loan_applied` codes and known
 * aliases. Products the LMS has no code for are sent as `other` with their
 * name (decision D5). Existing rows are not overwritten.
 */
class LoanProductSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ($this->products() as $order => [$code, $name, $lmsCode, $aliases]) {
            $product = LoanProduct::query()->firstOrCreate(['code' => $code], [
                'name' => $name,
                'lms_code' => $lmsCode,
                'is_active' => true,
                'sort_order' => ($order + 1) * 10,
            ]);

            foreach ($aliases as $alias) {
                $product->aliases()->firstOrCreate(['alias' => $alias]);
            }
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?string, 3: list<string>}>
     */
    private function products(): array
    {
        return [
            ['personal_loan', 'Personal Loan', 'personal_loan', ['pl', 'personal_loans']],
            ['home_loan', 'Home Loan', 'home_loan', ['hl', 'housing_loan', 'home_loans']],
            ['car_loan', 'Car Loan', 'car_loan', ['auto_loan', 'new_car_loan', 'used_car_loan']],
            ['lap', 'Loan Against Property', 'lap', ['loan_against_property', 'mortgage_loan', 'property_loan']],
            ['business_loan', 'Business Loan', 'business_loan', ['bl', 'msme_loan', 'sme_loan']],
            ['credit_card', 'Credit Card', 'credit_card', ['cc', 'credit_cards']],
            ['gold_loan', 'Gold Loan', 'gold_loan', []],
            ['education_loan', 'Education Loan', 'education_loan', ['student_loan']],
            ['overdraft', 'Overdraft', 'overdraft', ['od']],
            ['flexi_hybrid_term_loan', 'Flexi Hybrid Term Loan', 'other', ['flexi_loan', 'hybrid_term_loan']],
            ['two_wheeler_loan', 'Two Wheeler Loan', 'other', ['bike_loan', 'two_wheeler']],
            ['term_loan', 'Term Loan', 'other', []],
            ['tractor_loan', 'Tractor Loan', 'other', []],
            ['mudra_loan', 'Mudra Loan', 'other', ['pmmy', 'mudra']],
            ['debt_consolidation', 'Debt Consolidation', 'other', []],
            ['unspecified', 'Not specified', null, ['none', 'na', 'not_specified']],
        ];
    }
}
