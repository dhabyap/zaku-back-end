<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class TransactionParserService
{
    /**
     * @return array{description:string, amount:int, category:Category, type:string}
     */
    public function parse(string $message): array
    {
        $normalized = Str::lower($message);
        $amount = $this->parseAmount($normalized);
        $type = $this->parseType($normalized);
        $category = $this->parseCategory($normalized, $type);

        return [
            'description' => $this->parseDescription($message, $amount),
            'amount' => $amount,
            'category' => $category,
            'type' => $type,
        ];
    }


    private function parseAmount(string $message): int
    {
        // Handle formats like "13.000", "13,000", "13k", "13 rb", etc.
        if (preg_match('/(\d[\d.,]*)\s*(juta|jt|miliar|milyar|ribu|rb|k)\b/iu', $message, $matches)) {
            // "1.5jt" is a decimal, "1.500 ribu" uses the dot as thousands separator.
            $number = preg_match('/^\d+[.,]\d{1,2}$/', $matches[1])
                ? (float) str_replace(',', '.', $matches[1])
                : (float) str_replace(['.', ','], ['', '.'], $matches[1]);
            $multiplier = match (strtolower($matches[2])) {
                'juta', 'jt' => 1000000,
                'miliar', 'milyar' => 1000000000,
                default => 1000,
            };
            return (int) round($number * $multiplier);
        }
        // Take the largest number, so "beli 2 kopi 25000" is 25000 and not 2.
        if (preg_match_all('/\d[\d.,]*/u', $message, $matches)) {
            return max(array_map(fn (string $n) => (int) preg_replace('/[^\d]/', '', $n), $matches[0]));
        }

        return 0;
    }

    private function parseType(string $message): string
    {
        $incomeKeywords = ['gaji', 'bonus', 'dibayar', 'transfer masuk', 'dapat', 'dapet', 'dpt', 'pendapatan', 'fee'];

        return KeywordMatcher::containsAny($message, $incomeKeywords)
            ? Transaction::TYPE_INCOME
            : Transaction::TYPE_EXPENSE;
    }

    private function parseCategory(string $message, string $type): Category
    {
        /** @var Collection<int, Category> $categories */
        $categories = Category::query()
            ->whereIn('type', [$type, Category::TYPE_BOTH])
            ->get();

        foreach ($categories as $category) {
            foreach ($category->keywords ?? [] as $keyword) {
                if (KeywordMatcher::contains($message, $keyword)) {
                    return $category;
                }
            }
        }

        if ($type === Transaction::TYPE_INCOME) {
            $salary = Category::where('name', 'GAJI')->first();

            if ($salary) {
                return $salary;
            }
        }

        return Category::firstOrCreate(
            ['name' => 'LAINNYA'],
            ['icon' => '📌', 'type' => Category::TYPE_BOTH, 'keywords' => []],
        );
    }

    private function parseDescription(string $message, int $amount): string
    {
        $description = preg_replace('/(?:rp\s*)?\d[\d.,]*(?:\s*(?:juta|jt|miliar|milyar|ribu|rb|k))?/iu', '', $message) ?? $message;
        $description = preg_replace('/\b(beli|bayar|buat|untuk|pengeluaran|pemasukan|dapat|transfer masuk|makan)\b/iu', '', $description) ?? $description;
        $description = trim((string) preg_replace('/\s+/', ' ', $description));

        if ($description === '') {
            return $message;
        }

        return Str::ucfirst($description);
    }
}
