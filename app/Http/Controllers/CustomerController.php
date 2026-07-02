<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    /**
     * MySQL's default InnoDB FULLTEXT stopword list (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD).
     * These words are never indexed, so they must never be used as a mandatory search term.
     */
    private const FULLTEXT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en',
        'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
        'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who',
        'will', 'with', 'und', 'www',
    ];

    public function index(Request $request)
    {
        $query = Customer::query();

        if ($search = $request->input('search')) {
            // Split on the same word boundaries MySQL's FULLTEXT parser uses (any
            // non-alphanumeric character), so multi-part terms like a full email
            // address or a punctuated phone number tokenize the same way the
            // indexed data does. Words shorter than innodb_ft_min_token_size (3)
            // and MySQL's default stopwords (e.g. "com", "the", "www") are dropped
            // since neither is ever present in the index, so requiring them as a
            // mandatory ("+") term would force zero matches every time.
            $boolean = collect(preg_split('/[^\p{L}\p{N}]+/u', $search))
                ->filter(fn ($term) => mb_strlen($term) >= 3)
                ->reject(fn ($term) => in_array(mb_strtolower($term), self::FULLTEXT_STOPWORDS, true))
                ->map(fn ($term) => '+'.$term.'*')
                ->implode(' ');

            if ($boolean !== '') {
                $query->whereRaw(
                    'MATCH(name, email, phone, company) AGAINST (? IN BOOLEAN MODE)',
                    [$boolean]
                );
            }
        }

        $customers = $query->orderByDesc('id')->paginate(10)->withQueryString();

        return view('customers.index', compact('customers', 'search'));
    }

    public function create()
    {
        return view('customers.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'company' => 'nullable|string|max:255',
            'status' => 'required|in:active,inactive',
        ]);

        Customer::create($validated);

        return redirect()->route('customers.index')
            ->with('success', 'Customer created successfully.');
    }

    public function edit(Customer $customer)
    {
        return view('customers.edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'company' => 'nullable|string|max:255',
            'status' => 'required|in:active,inactive',
        ]);

        $customer->update($validated);

        return redirect()->route('customers.index')
            ->with('success', 'Customer updated successfully.');
    }

    public function destroy(Customer $customer)
    {
        $customer->delete();

        return redirect()->route('customers.index')
            ->with('success', 'Customer deleted successfully.');
    }
}
