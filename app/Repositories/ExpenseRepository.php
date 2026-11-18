<?php

namespace App\Repositories;

use App\Models\Expense;
use App\Repositories\Interfaces\ExpenseRepositoryInterface;

class ExpenseRepository implements ExpenseRepositoryInterface
{
    public function getAll(array $filters, int $perPage = 15)
    {
        $query = Expense::query()->with(['account', 'category', 'caisse', 'subCategory']);

        if (! empty($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        if (! empty($filters['account_id'])) {
            $query->where('account_id', $filters['account_id']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('date', '>=', $filters['start_date']);
        }

        if (! empty($filters['end_date'])) {
            $query->where('date', '<=', $filters['end_date']);
        }

        if (! empty($filters['month']) && ! empty($filters['year'])) {
            $query->whereYear('date', $filters['year'])->whereMonth('date', $filters['month']);
        }

        return $query->latest('date')->paginate($perPage);
    }

    public function getById(string $id)
    {
        return Expense::findOrFail($id);
    }

    public function create(array $data)
    {
        return Expense::create($data);
    }

    public function update(string $id, array $data)
    {
        $expense = $this->getById($id);
        $expense->update($data);

        return $expense;
    }

    public function delete(string $id)
    {
        $expense = $this->getById($id);

        return $expense->delete();
    }
}
