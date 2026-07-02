<?php

namespace App\Actions\Customers;

use App\Models\Customer;

class CreateCustomerAction
{
    /**
     * @param  array{name: string, email: ?string, phone: ?string, company: ?string, status: string}  $data
     */
    public function execute(array $data): Customer
    {
        return Customer::create($data);
    }
}
