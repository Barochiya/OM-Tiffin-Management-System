<?php
declare(strict_types=1);
namespace OMT;

final class ExpenseCategories {
    private const ID = 'ba7e00000000000000000001';
    private const COLLECTION = 'expensecategories';
    private const DEFAULTS = [
        'groceries' => ['Grocery', 'General Grocery', 'Atta', 'Rice', 'Dal and Pulses', 'Oil', 'Spices', 'Sugar', 'Salt', 'Besan', 'Maida', 'Other Grocery'],
        'vegetables' => ['Vegetables', 'General Vegetables (All Vegetables)', 'Potato', 'Onion', 'Tomato', 'Green Vegetables', 'Other Vegetables'],
        'dairy' => ['Milk & Dairy', 'Milk', 'Curd', 'Paneer', 'Buttermilk', 'Ghee', 'Butter', 'Other Dairy Products'],
        'rent' => ['Rent', 'Kitchen Rent', 'Storage Rent', 'Other Rent'],
        'electricity' => ['Electricity', 'Electricity Bill', 'Other Electricity Charges'],
        'gas' => ['Gas', 'Gas Bill', 'Gas Cylinder', 'Other Gas Charges'],
        'water' => ['Water', 'Water Bill', 'Drinking Water', 'Other Water Expenses'],
        'supplies' => ['Packaging', 'Food Containers', 'Carry Bags', 'Foil', 'Other Packaging'],
        'delivery' => ['Transport & Delivery', 'Petrol', 'Diesel', 'Delivery Charges', 'Vehicle Maintenance', 'Other Transport Expenses'],
        'cleaning' => ['Cleaning & Hygiene', 'Cleaning Materials', 'Dishwashing Products', 'Sanitizer', 'Other Cleaning Expenses'],
        'maintenance' => ['Maintenance & Repairs', 'Kitchen Equipment Repair', 'Electrical Repair', 'General Repair', 'Other Maintenance'],
        'equipment' => ['Kitchen Equipment', 'Utensils', 'Appliances', 'Kitchen Equipment', 'Other Equipment'],
        'communication' => ['Internet & Communication', 'Internet Bill', 'Mobile Recharge', 'Other Communication Charges'],
        'software' => ['Software & Services', 'Hosting', 'Domain', 'WhatsApp API', 'Software Charges', 'Other Software Services'],
        'marketing' => ['Marketing', 'Advertisement', 'Printing', 'Promotion', 'Other Marketing Expenses'],
        'fees' => ['Government & Professional Fees', 'FSSAI', 'Registration', 'License Fees', 'Professional Fees', 'Other Government Fees'],
        'other' => ['Other Expenses', 'Other'],
        'payroll' => ['Worker Salary', 'Payroll'],
    ];
    private const RESERVED = [
        'foodgroceries' => 'groceries', 'grocery' => 'groceries', 'groceries' => 'groceries',
        'staffwages' => 'payroll', 'workersalary' => 'payroll', 'salary' => 'payroll',
        'deliverytransport' => 'delivery', 'suppliespackaging' => 'supplies',
        'maintenance' => 'maintenance', 'other' => 'other',
    ];

    public function __construct(private readonly Store $store) {}

    private static function normalized(string $name): string {
        return preg_replace('/[^\p{L}\p{N}\p{M}]+/u', '', mb_strtolower($name, 'UTF-8')) ?? '';
    }

    private static function defaults(): array {
        $items = [];
        foreach (self::DEFAULTS as $id => $children) {
            $name = array_shift($children);
            $order = count($items);
            $items[$id] = ['id'=>$id, 'parent'=>null, 'name'=>$name, 'order'=>$order, 'active'=>true];
            foreach ($children as $index => $child) {
                $slug = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $child), '-'));
                $key = "$id/$slug";
                $items[$key] = ['id'=>$key, 'parent'=>$id, 'name'=>$child, 'order'=>$index, 'active'=>true];
            }
        }
        return $items;
    }

    public function catalog(): array {
        $saved = $this->store->get(self::COLLECTION, self::ID);
        $items = array_replace(self::defaults(), $saved['overrides'] ?? []);
        if (!array_filter($items,fn($item)=>$item['parent']===null && self::normalized($item['name'])===self::normalized('WhatsApp / Meta Messaging Charges'))) {
            $items['meta-messaging']=['id'=>'meta-messaging','parent'=>null,'name'=>'WhatsApp / Meta Messaging Charges','order'=>count($items),'active'=>true,'automatic'=>true];
        }
        $items = sorted(array_values($items), ['order'=>1, 'name'=>1, 'id'=>1]);
        return ['revision'=>$saved['revision'] ?? 0, 'items'=>$items];
    }

    public function select(string $category, string $subcategory, ?array $old): void {
        $items = array_column($this->catalog()['items'], null, 'id');
        $main = $items[$category] ?? null;
        $child = $items[$subcategory] ?? null;
        if ($category === 'meta-messaging' || $category === 'payroll' || !$main || $main['parent'] !== null) {
            throw new HttpError(400, 'Choose a valid main category');
        }
        if (($old['category'] ?? null) === $category && ($old['subcategory'] ?? '') === $subcategory) return;
        if (!$main['active']) throw new HttpError(400, 'Choose an active category');
        if ($subcategory !== '') {
            if (!$child || $child['parent'] !== $category || !$child['active']) {
                throw new HttpError(400, 'Choose an active subcategory for this category');
            }
            return;
        }
        foreach ($items as $item) {
            if ($item['parent'] === $category && $item['active']) {
                throw new HttpError(400, 'Choose a subcategory');
            }
        }
    }

    public function save(array $body, string $actor): array {
        return $this->store->transaction(function () use ($body, $actor) {
            $saved = $this->store->get(self::COLLECTION, self::ID);
            $revision = $saved['revision'] ?? 0;
            if (($body['revision'] ?? null) !== $revision) throw new HttpError(409, 'Categories changed. Refresh and retry.');
            $items = array_column($this->catalog()['items'], null, 'id');
            $id = $body['id'] ?? null;
            if ($id !== null && (!is_string($id) || !isset($items[$id]))) throw new HttpError(404, 'Category not found');
            $current = $id === null ? null : $items[$id];
            $parent = $body['parent'] ?? null;
            if (($current && $parent !== $current['parent']) ||
                ($parent !== null && (!is_string($parent) || !isset($items[$parent]) || $items[$parent]['parent'] !== null))) {
                throw new HttpError(400, 'Choose a valid main category');
            }
            if ($id === 'meta-messaging' || $parent === 'meta-messaging') throw new HttpError(400,'Managed by statement reconciliation');
            if ($id === 'payroll' || $parent === 'payroll') throw new HttpError(400, 'Worker Salary is managed by payroll');
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            $normalized = self::normalized($name);
            $order = $body['order'] ?? null;
            $active = $body['active'] ?? null;
            if ($normalized === '' || strlen($name) > 180 || preg_match('/\p{C}/u', $name) ||
                !is_int($order) || $order < 0 || $order > 10000 || !is_bool($active)) {
                throw new HttpError(400, 'Enter a valid category name, display order and status');
            }
            if ($parent === null && isset(self::RESERVED[$normalized]) && self::RESERVED[$normalized] !== $id) {
                throw new HttpError(409, 'That category already exists');
            }
            foreach ($items as $item) {
                if ($item['id'] !== $id && $item['parent'] === $parent && self::normalized($item['name']) === $normalized) {
                    throw new HttpError(409, 'That category already exists');
                }
            }
            $id ??= bin2hex(random_bytes(12));
            $next = compact('id', 'parent', 'name', 'order', 'active');
            $document = $saved ?? ['_id'=>self::ID, 'overrides'=>[], 'history'=>[]];
            $document['revision'] = $revision + 1;
            $document['overrides'][$id] = $next;
            $document['history'][] = ['actor'=>$actor, 'at'=>gmdate(DATE_ATOM), 'before'=>$current, 'after'=>$next];
            $this->store->prepareExpenseCategoryCollection();
            $this->store->put(self::COLLECTION, $document, $saved === null);
            return success($this->catalog());
        });
    }
}
