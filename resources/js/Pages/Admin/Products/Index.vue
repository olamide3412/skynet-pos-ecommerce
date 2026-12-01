<script setup>
import { Head, Link, useForm, router, usePage } from '@inertiajs/vue3';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { ref, watch, computed, onMounted, onUnmounted } from 'vue';
import { useToast } from 'vue-toastification';
import debounce from 'lodash/debounce';

const toast = useToast();
const page = usePage();
const props = defineProps({
    products:       Object,
    categories:     Array,
    brands: {
        type: Array,
        default: () => []
    },
    store_settings: Object,
    filters: {
        type: Object,
        default: () => ({})
    }
});

// Local mutable copy of brands for filter dropdowns & bulk brand modal
const localBrands = ref([...(props.brands || [])]);
watch(() => props.brands, (val) => {
    localBrands.value = [...(val || [])];
});

// Current catalog URL (preserves search, filters, and page number when navigating to Create/Edit)
const currentListUrl = computed(() => {
    return page.url || route('admin.products.index');
});

const getCreateProductUrl = () => route('admin.products.create', { return_url: currentListUrl.value });
const getEditProductUrl   = (id) => route('admin.products.edit', { product: id, return_url: currentListUrl.value });

// Table Filters
const search = ref(props.filters?.search || '');
const filterCategory = ref(props.filters?.category_id || '');
const filterBrand = ref(props.filters?.brand_id || '');
const filterStatus = ref(props.filters?.status || '');
const filterInventorySource = ref(props.filters?.inventory_source || '');
const filterExpiryStatus = ref(props.filters?.expiry_status || '');
const filterSort = ref(props.filters?.sort || 'latest');
const perPage = ref(props.filters?.per_page || '25');
const showMobileFilters = ref(false);

const activeFilterCount = computed(() => {
    let count = 0;
    if (filterCategory.value) count++;
    if (filterBrand.value) count++;
    if (filterStatus.value) count++;
    if (filterInventorySource.value) count++;
    if (filterExpiryStatus.value) count++;
    if (filterSort.value && filterSort.value !== 'latest') count++;
    if (perPage.value && perPage.value !== '25') count++;
    return count;
});

const runFilterQuery = () => {
    router.get(route('admin.products.index'), {
        search: search.value || undefined,
        category_id: filterCategory.value || undefined,
        brand_id: filterBrand.value || undefined,
        status: filterStatus.value || undefined,
        inventory_source: filterInventorySource.value || undefined,
        expiry_status: filterExpiryStatus.value || undefined,
        sort: filterSort.value !== 'latest' ? filterSort.value : undefined,
        per_page: perPage.value !== '25' ? perPage.value : undefined,
    }, { preserveState: true, replace: true });
};

const applySearchFilter = debounce(runFilterQuery, 600);
const applyFilters = debounce(() => {
    applySearchFilter.cancel();
    runFilterQuery();
}, 300);

watch(search, applySearchFilter);
watch([filterCategory, filterBrand, filterStatus, filterInventorySource, filterExpiryStatus, filterSort, perPage], applyFilters);

const clearFilters = () => {
    search.value = '';
    filterCategory.value = '';
    filterBrand.value = '';
    filterStatus.value = '';
    filterInventorySource.value = '';
    filterExpiryStatus.value = '';
    filterSort.value = 'latest';
    perPage.value = '25';
};

const toggleSort = (field) => {
    if (field === 'name') {
        filterSort.value = filterSort.value === 'name_asc' ? 'name_desc' : 'name_asc';
    } else if (field === 'price') {
        filterSort.value = filterSort.value === 'price_asc' ? 'price_desc' : 'price_asc';
    } else if (field === 'stock') {
        filterSort.value = filterSort.value === 'qty_desc' ? 'qty_asc' : 'qty_desc';
    }
};

// ── Export Dropdown State ─────────────────────────────────────
const showExportMenu = ref(false);
const exportDropdownRef = ref(null);

const getExportUrl = (source) => {
    const params = new URLSearchParams();
    if (source && source !== 'both') {
        params.append('source', source);
    } else {
        params.append('source', 'both');
    }
    if (search.value) params.append('search', search.value);
    if (filterCategory.value) params.append('category_id', filterCategory.value);
    if (filterBrand.value) params.append('brand_id', filterBrand.value);
    if (filterStatus.value) params.append('status', filterStatus.value);
    if (filterSort.value && filterSort.value !== 'latest') params.append('sort', filterSort.value);

    const qs = params.toString();
    return route('admin.products.export') + (qs ? `?${qs}` : '');
};

// ── Import Modal State ────────────────────────────────────────
const showImportModal = ref(false);
const importFileRef   = ref(null);
const importForm      = useForm({
    file: null,
    import_mode: 'both', // 'both', 'ecommerce', 'pos'
});

const handleImportFileChange = (e) => {
    const file = e.target.files?.[0];
    importForm.file = file || null;
};

const submitImport = () => {
    if (!importForm.file) {
        toast.warning('Please select a CSV file to import.');
        return;
    }
    importForm.post(route('admin.products.import'), {
        preserveScroll: true,
        onSuccess: () => {
            showImportModal.value = false;
            importForm.reset();
            if (importFileRef.value) importFileRef.value.value = '';
        },
        onError: (errors) => {
            const firstErr = Object.values(errors)[0];
            if (firstErr) toast.error(firstErr);
        }
    });
};

const handleClickOutsideExport = (e) => {
    if (showExportMenu.value && exportDropdownRef.value && !exportDropdownRef.value.contains(e.target)) {
        showExportMenu.value = false;
    }
};

onMounted(() => {
    document.addEventListener('mousedown', handleClickOutsideExport);
});

onUnmounted(() => {
    document.removeEventListener('mousedown', handleClickOutsideExport);
});

const getEffectiveCostPrice = (p) => {
    if (!p) return 0;
    const prodCost = p.cost_price !== null && p.cost_price !== undefined && p.cost_price !== '' ? Number(p.cost_price) : null;
    const posBuying = p.synced_pos_item?.buying_price !== null && p.synced_pos_item?.buying_price !== undefined && p.synced_pos_item?.buying_price !== ''
        ? Number(p.synced_pos_item.buying_price)
        : null;

    if (p.inventory_source === 'pos') {
        if (posBuying !== null && posBuying > 0) return posBuying;
        if (prodCost !== null && prodCost > 0) return prodCost;
        return posBuying ?? prodCost ?? 0;
    }

    if (prodCost !== null && prodCost > 0) return prodCost;
    if (posBuying !== null && posBuying > 0) return posBuying;
    return prodCost ?? posBuying ?? 0;
};

const deleteProduct = (id) => {
    if (!confirm('Delete this product? This cannot be undone.')) return;
    Link; // placeholder — using useForm for delete
    useForm({}).delete(route('admin.products.destroy', id), {
        //onSuccess: () => toast.success('Product deleted.'),
    });
};

// ── Stock Adjustment (Ecommerce Only) ────────────────────────
const showStockAdjustModal = ref(false);
const adjustingProduct = ref(null);
const stockAdjustForm = useForm({
    product_id: null,
    variant_id: null,
    mode: 'add', // 'add', 'subtract', 'set'
    quantity: 1,
    reason: 'Physical Stock Audit / Recount',
    notes: '',
});

const openStockAdjustModal = (product) => {
    adjustingProduct.value = product;
    stockAdjustForm.product_id = product.id;
    stockAdjustForm.variant_id = null;
    stockAdjustForm.mode = 'add';
    stockAdjustForm.quantity = 1;
    stockAdjustForm.reason = 'Physical Stock Audit / Recount';
    stockAdjustForm.notes = '';
    showStockAdjustModal.value = true;
};

const closeStockAdjustModal = () => {
    showStockAdjustModal.value = false;
    adjustingProduct.value = null;
};

const submitStockAdjustment = () => {
    stockAdjustForm.post(route('admin.inventory.adjustments.store'), {
        preserveScroll: true,
        onSuccess: () => {
            closeStockAdjustModal();
        },
    });
};

// ── Multi-select & Bulk Actions ───────────────────────────
const selectedIds = ref([]);
const bulkProcessing = ref(false);

const isAllSelected = computed(() => {
    const list = props.products.data || [];
    return list.length > 0 && list.every(p => selectedIds.value.includes(p.id));
});

const isIndeterminate = computed(() => {
    const list = props.products.data || [];
    const count = list.filter(p => selectedIds.value.includes(p.id)).length;
    return count > 0 && count < list.length;
});

const toggleSelectAll = () => {
    const list = props.products.data || [];
    if (isAllSelected.value) {
        selectedIds.value = [];
    } else {
        selectedIds.value = list.map(p => p.id);
    }
};

const toggleSelect = (id) => {
    const idx = selectedIds.value.indexOf(id);
    if (idx > -1) {
        selectedIds.value.splice(idx, 1);
    } else {
        selectedIds.value.push(id);
    }
};

const clearSelection = () => {
    selectedIds.value = [];
};

// Bulk Modals state
const showBulkCategoryModal = ref(false);
const targetCategoryId = ref('');

const showBulkBrandModal = ref(false);
const targetBrandId = ref('');

const showBulkPriceModal = ref(false);
const bulkPriceOperation = ref('increase');
const bulkPriceType = ref('percentage');
const bulkPriceAmount = ref('');

const showBulkDeleteModal = ref(false);
const showBulkMoveToEcommerceModal = ref(false);

const selectedPosProducts = computed(() => {
    const list = props.products.data || [];
    return list.filter(p => selectedIds.value.includes(p.id) && p.inventory_source === 'pos');
});

const executeBulkAction = (action, extraData = {}) => {
    if (!selectedIds.value.length) return;
    bulkProcessing.value = true;
    router.post(route('admin.products.bulk-action'), {
        ids: selectedIds.value,
        action,
        ...extraData
    }, {
        preserveScroll: true,
        onSuccess: () => {
            selectedIds.value = [];
            showBulkCategoryModal.value = false;
            showBulkBrandModal.value = false;
            showBulkPriceModal.value = false;
            showBulkDeleteModal.value = false;
            showBulkMoveToEcommerceModal.value = false;
        },
        onFinish: () => {
            bulkProcessing.value = false;
        }
    });
};

const submitBulkCategory = () => {
    if (!targetCategoryId.value) return;
    executeBulkAction('update_category', { category_id: targetCategoryId.value });
};

const submitBulkBrand = () => {
    executeBulkAction('update_brand', { brand_id: targetBrandId.value === 'none' ? null : targetBrandId.value });
};

const submitBulkPrice = () => {
    if (!bulkPriceAmount.value || bulkPriceAmount.value <= 0) return;
    executeBulkAction('update_prices', {
        price_operation: bulkPriceOperation.value,
        price_type: bulkPriceType.value,
        price_amount: bulkPriceAmount.value
    });
};

const submitBulkDelete = () => {
    executeBulkAction('delete');
};

const submitBulkMoveToEcommerce = () => {
    executeBulkAction('move_to_ecommerce');
};
</script>

<template>
    <Head title="Manage Products" />
    <AdminLayout>
        <div class="container mx-auto px-3 sm:px-4 py-4 sm:py-8 text-black dark:text-white max-w-7xl">

            <!-- ── Header ─────────────────────────────────── -->
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 sm:gap-4 mb-5 sm:mb-8">
                <div>
                    <h1 class="text-xl sm:text-2xl font-bold">Catalog Management</h1>
                </div>
                <div class="flex flex-wrap items-center gap-2 sm:gap-3">
                        <div ref="exportDropdownRef" class="relative">
                            <button
                                @click="showExportMenu = !showExportMenu"
                                type="button"
                                class="border border-gray-300 dark:border-gray-600 font-semibold py-2 px-3 sm:px-4 rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700 transition text-xs sm:text-sm flex items-center gap-1.5 sm:gap-2 text-gray-700 dark:text-gray-200 shadow-xs cursor-pointer"
                                title="Export products to CSV"
                            >
                                <svg class="w-4 h-4 text-emerald-600 dark:text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                <span>Export</span>
                                <svg class="w-3.5 h-3.5 text-gray-400 transition-transform duration-150" :class="showExportMenu ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                </svg>
                            </button>

                            <!-- Dropdown Menu -->
                            <transition
                                enter-active-class="transition duration-100 ease-out"
                                enter-from-class="transform scale-95 opacity-0"
                                enter-to-class="transform scale-100 opacity-100"
                                leave-active-class="transition duration-75 ease-in"
                                leave-from-class="transform scale-100 opacity-100"
                                leave-to-class="transform scale-95 opacity-0"
                            >
                                <div
                                    v-if="showExportMenu"
                                    class="absolute left-0 sm:left-auto sm:right-0 mt-2 w-64 bg-white dark:bg-gray-800 rounded-xl shadow-xl border border-gray-200 dark:border-gray-700 py-1.5 z-50 text-left"
                                >
                                    <div class="px-3.5 py-2 text-xs font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between">
                                        <span>Export Options</span>
                                        <span class="text-[10px] text-emerald-600 font-mono font-bold">.csv</span>
                                    </div>
                                    <div class="p-1 space-y-0.5">
                                        <a
                                            :href="getExportUrl('both')"
                                            target="_blank"
                                            @click="showExportMenu = false"
                                            class="flex items-start gap-2.5 px-3 py-2 rounded-lg text-sm hover:bg-emerald-50 dark:hover:bg-emerald-950/30 transition group cursor-pointer"
                                        >
                                            <span class="text-base mt-0.5">📦</span>
                                            <div>
                                                <div class="font-semibold text-gray-900 dark:text-white group-hover:text-emerald-600 dark:group-hover:text-emerald-400">All Items (Both)</div>
                                                <div class="text-[11px] text-gray-500 dark:text-gray-400">Export both Ecommerce & POS products</div>
                                            </div>
                                        </a>
                                        <a
                                            :href="getExportUrl('ecommerce')"
                                            target="_blank"
                                            @click="showExportMenu = false"
                                            class="flex items-start gap-2.5 px-3 py-2 rounded-lg text-sm hover:bg-blue-50 dark:hover:bg-blue-950/30 transition group cursor-pointer"
                                        >
                                            <span class="text-base mt-0.5">🌐</span>
                                            <div>
                                                <div class="font-semibold text-gray-900 dark:text-white group-hover:text-blue-600 dark:group-hover:text-blue-400">Ecommerce Items Only</div>
                                                <div class="text-[11px] text-gray-500 dark:text-gray-400">Online warehouse products only</div>
                                            </div>
                                        </a>
                                        <a
                                            :href="getExportUrl('pos')"
                                            target="_blank"
                                            @click="showExportMenu = false"
                                            class="flex items-start gap-2.5 px-3 py-2 rounded-lg text-sm hover:bg-purple-50 dark:hover:bg-purple-950/30 transition group cursor-pointer"
                                        >
                                            <span class="text-base mt-0.5">🏬</span>
                                            <div>
                                                <div class="font-semibold text-gray-900 dark:text-white group-hover:text-primary dark:group-hover:text-primary">POS Items Only</div>
                                                <div class="text-[11px] text-gray-500 dark:text-gray-400">Products linked to POS branch inventory</div>
                                            </div>
                                        </a>
                                    </div>
                                </div>
                            </transition>
                        </div>

                        <!-- Import Button -->
                        <button
                            @click="showImportModal = true"
                            type="button"
                            class="border border-gray-300 dark:border-gray-600 font-semibold py-2 px-3 sm:px-4 rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700 transition text-xs sm:text-sm flex items-center gap-1.5 sm:gap-2 text-gray-700 dark:text-gray-200 shadow-xs cursor-pointer"
                            title="Import products from CSV"
                        >
                            <svg class="w-4 h-4 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                            </svg>
                            <span>Import</span>
                        </button>

                        <Link :href="getCreateProductUrl()" class="bg-primary hover:bg-primary-dark text-white font-bold py-2 px-3.5 sm:px-5 rounded-lg shadow flex items-center gap-1.5 sm:gap-2 text-xs sm:text-sm cursor-pointer">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                            Add Product
                        </Link>
                </div>
            </div>

            <!-- ── Filters ────────────────────────────────── -->
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border dark:border-gray-700 p-3 sm:p-4 mb-4 sm:mb-6 sm:flex sm:flex-wrap sm:gap-4 sm:items-end">
                <!-- Search + Mobile Filters Toggle Row -->
                <div class="flex items-end gap-2 sm:flex-1 sm:min-w-[200px]">
                    <div class="flex-1 min-w-0">
                        <label class="hidden sm:block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Search Products</label>
                        <div class="relative">
                            <svg class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                            </svg>
                            <input v-model="search" type="text" placeholder="Search name, SKU, URL..."
                                class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white pl-9 pr-8 py-2 text-sm focus:ring-primary focus:border-primary" />
                            <button
                                v-if="search"
                                type="button"
                                @click="search = ''"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 cursor-pointer"
                                title="Clear search"
                            >
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <!-- Mobile Collapsible Filters Button -->
                    <button
                        type="button"
                        @click="showMobileFilters = !showMobileFilters"
                        class="sm:hidden shrink-0 h-[38px] px-3 rounded-lg border text-xs font-semibold flex items-center gap-1.5 transition cursor-pointer"
                        :class="showMobileFilters || activeFilterCount > 0
                            ? 'border-primary bg-primary/10 text-primary'
                            : 'border-gray-300 dark:border-gray-600 bg-gray-50 dark:bg-gray-700 text-gray-700 dark:text-gray-200'"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/>
                        </svg>
                        <span>Filters</span>
                        <span v-if="activeFilterCount > 0" class="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 rounded-full bg-primary text-white text-[10px] font-bold">
                            {{ activeFilterCount }}
                        </span>
                        <svg class="w-3.5 h-3.5 transition-transform duration-150" :class="showMobileFilters ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                        </svg>
                    </button>
                </div>

                <!-- Filter & Sort Dropdowns (Collapsed by default on mobile; always inline on sm+) -->
                <div :class="showMobileFilters ? 'grid grid-cols-2 gap-3 pt-3 mt-3 border-t border-gray-200 dark:border-gray-700 sm:border-0 sm:pt-0 sm:mt-0 sm:contents' : 'hidden sm:contents'">
                <div class="w-full sm:w-auto sm:min-w-[150px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Category</label>
                    <select v-model="filterCategory" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="">All Categories</option>
                        <template v-for="parent in categories" :key="parent.id">
                            <optgroup v-if="parent.children?.length" :label="parent.name">
                                <option :value="parent.id">{{ parent.name }} (All)</option>
                                <option v-for="sub in parent.children" :key="sub.id" :value="sub.id">↳ {{ sub.name }}</option>
                            </optgroup>
                            <option v-else :value="parent.id">{{ parent.name }}</option>
                        </template>
                    </select>
                </div>

                <div class="w-full sm:w-auto sm:min-w-[150px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Brand</label>
                    <select v-model="filterBrand" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="">All Brands</option>
                        <option value="none">— No Brand —</option>
                        <option v-for="b in localBrands" :key="b.id" :value="b.id">{{ b.name }}</option>
                    </select>
                </div>

                <div class="w-full sm:w-auto sm:min-w-[150px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Status</label>
                    <select v-model="filterStatus" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="">All Statuses</option>
                        <option value="active">Active</option>
                        <option value="inactive">Inactive</option>
                    </select>
                </div>

                <div class="w-full sm:w-auto sm:min-w-[160px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Source</label>
                    <select v-model="filterInventorySource" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="">All Sources (Both)</option>
                        <option value="ecommerce">Ecommerce Only</option>
                        <option value="pos">POS Branch Items</option>
                    </select>
                </div>

                <div v-if="$page.props.store_settings?.enable_product_expiry_tracking === '1'" class="w-full sm:w-auto sm:min-w-[160px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">⏳ Expiry Status</label>
                    <select v-model="filterExpiryStatus" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="">All Expiry</option>
                        <option value="expired">🔴 Expired Only</option>
                        <option value="expiring_soon">🟡 Expiring Soon</option>
                        <option value="valid">🟢 Fresh / Valid</option>
                        <option value="has_expiry">⏳ Has Expiry Date</option>
                        <option value="no_expiry">⚪ No Expiry Date Set</option>
                    </select>
                </div>

                <div class="w-full sm:w-auto sm:min-w-[170px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Sort By</label>
                    <select v-model="filterSort" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="latest">Newest First</option>
                        <option value="oldest">Oldest First</option>
                        <option value="name_asc">Name: A to Z</option>
                        <option value="name_desc">Name: Z to A</option>
                        <option value="qty_desc">Stock: High to Low</option>
                        <option value="qty_asc">Stock: Low to High</option>
                        <option value="price_asc">Price: Low to High</option>
                        <option value="price_desc">Price: High to Low</option>
                        <template v-if="$page.props.store_settings?.enable_product_expiry_tracking === '1'">
                            <option value="expiry_asc">⏳ Expiry: Soonest First</option>
                            <option value="expiry_desc">⏳ Expiry: Furthest First</option>
                        </template>
                    </select>
                </div>

                <div class="w-full sm:w-auto sm:min-w-[130px]">
                    <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">Per Page</label>
                    <select v-model="perPage" 
                        class="w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-2.5 sm:px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                        <option value="all">All</option>
                    </select>
                </div>

                <div v-if="search || filterCategory || filterBrand || filterStatus || filterInventorySource || filterExpiryStatus || filterSort !== 'latest' || perPage !== '25'" class="col-span-2 sm:col-span-1 sm:w-auto">
                    <button @click="clearFilters" class="w-full sm:w-auto px-4 py-2 text-sm font-semibold text-gray-600 dark:text-gray-300 bg-gray-100 dark:bg-gray-700 rounded-md hover:bg-gray-200 dark:hover:bg-gray-600 transition h-[38px]">
                        Clear Filters
                    </button>
                </div>
                </div>
            </div>

            <!-- ── Bulk Action Toolbar ────────────────────── -->
            <transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="transform -translate-y-2 opacity-0"
                enter-to-class="transform translate-y-0 opacity-100"
                leave-active-class="transition duration-150 ease-in"
                leave-from-class="transform translate-y-0 opacity-100"
                leave-to-class="transform -translate-y-2 opacity-0"
            >
                <div v-if="selectedIds.length > 0" class="mb-4 bg-primary-soft border border-primary-soft rounded-xl p-3.5 shadow-sm flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-2.5">
                        <span class="inline-flex items-center justify-center bg-primary text-white text-xs font-bold px-2.5 py-1 rounded-full shadow-xs">
                            {{ selectedIds.length }}
                        </span>
                        <span class="text-sm font-semibold text-primary">
                            {{ selectedIds.length === 1 ? '1 product selected' : `${selectedIds.length} products selected` }}
                        </span>
                        <button
                            type="button"
                            @click="clearSelection"
                            class="text-xs text-primary hover:opacity-80 underline cursor-pointer ml-1"
                        >
                            Deselect all
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <!-- Move Category -->
                        <button
                            type="button"
                            @click="showBulkCategoryModal = true"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 rounded-lg text-xs font-semibold border border-gray-300 dark:border-gray-600 transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            <svg class="w-3.5 h-3.5 text-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/></svg>
                            Change Category
                        </button>

                        <!-- Set Brand -->
                        <button
                            type="button"
                            @click="showBulkBrandModal = true"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-gray-50 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 rounded-lg text-xs font-semibold border border-gray-300 dark:border-gray-600 transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            <span class="text-primary">🏷️</span>
                            Set Brand
                        </button>

                        <!-- Make Active -->
                        <button
                            type="button"
                            @click="executeBulkAction('update_status', { status: true })"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-green-50 dark:hover:bg-green-950/40 text-green-700 dark:text-green-400 rounded-lg text-xs font-semibold border border-green-200 dark:border-green-800 transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            <span class="w-2 h-2 rounded-full bg-green-500"></span>
                            Make Active
                        </button>

                        <!-- Make Inactive -->
                        <button
                            type="button"
                            @click="executeBulkAction('update_status', { status: false })"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-amber-50 dark:hover:bg-amber-950/40 text-amber-700 dark:text-amber-400 rounded-lg text-xs font-semibold border border-amber-200 dark:border-amber-800 transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            <span class="w-2 h-2 rounded-full bg-gray-400"></span>
                            Make Inactive
                        </button>

                        <!-- Featured Toggle -->
                        <button
                            type="button"
                            @click="executeBulkAction('update_featured', { is_featured: true })"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-yellow-50 dark:hover:bg-yellow-950/40 text-yellow-700 dark:text-yellow-400 rounded-lg text-xs font-semibold border border-yellow-200 dark:border-yellow-800 transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                            title="Mark as Featured Products"
                        >
                            ★ Feature
                        </button>

                        <!-- New Tag Toggle -->
                        <button
                            type="button"
                            @click="executeBulkAction('update_new', { is_new: true })"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-primary-soft text-primary rounded-lg text-xs font-semibold border border-primary-soft transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                            title="Mark with 'NEW' badge"
                        >
                            ✦ Tag New
                        </button>

                        <!-- Adjust Prices -->
                        <button
                            type="button"
                            @click="showBulkPriceModal = true"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-white dark:bg-gray-800 hover:bg-secondary-soft text-secondary rounded-lg text-xs font-semibold border border-secondary-soft transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            ₦ Adjust Prices
                        </button>

                        <!-- Move to Ecommerce (Only enabled when selected POS items > 0) -->
                        <button
                            type="button"
                            @click="showBulkMoveToEcommerceModal = true"
                            :disabled="bulkProcessing || selectedPosProducts.length === 0"
                            :class="selectedPosProducts.length > 0 
                                ? 'bg-white dark:bg-gray-800 hover:bg-indigo-50 dark:hover:bg-indigo-950/40 text-indigo-600 dark:text-indigo-400 border-indigo-200 dark:border-indigo-800 cursor-pointer shadow-xs' 
                                : 'bg-gray-100 dark:bg-gray-800 text-gray-400 dark:text-gray-500 border-gray-200 dark:border-gray-700 cursor-not-allowed opacity-60'"
                            class="px-3 py-1.5 rounded-lg text-xs font-semibold border transition flex items-center gap-1.5"
                            :title="selectedPosProducts.length === 0 ? 'Only POS-linked items can be moved to Ecommerce' : 'Move selected POS items to Ecommerce Only'"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                            </svg>
                            Move to Ecommerce
                        </button>

                        <!-- Delete Selected -->
                        <button
                            type="button"
                            @click="showBulkDeleteModal = true"
                            :disabled="bulkProcessing"
                            class="px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-xs font-semibold transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50"
                        >
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                            Delete Selected
                        </button>
                    </div>
                </div>
            </transition>

            <!-- ── Product List ───────────────────────────── -->
            <div class="bg-white dark:bg-gray-800 rounded-xl shadow border dark:border-gray-700 overflow-hidden">

                <!-- Mobile Card View (< lg) -->
                <div class="lg:hidden">
                    <!-- Mobile Select-All Bar -->
                    <div v-if="products.data?.length" class="px-4 py-2.5 bg-gray-50 dark:bg-gray-900/50 border-b dark:border-gray-700 flex items-center justify-between gap-3">
                        <label class="inline-flex items-center gap-2.5 cursor-pointer text-xs font-semibold text-gray-600 dark:text-gray-300">
                            <input
                                type="checkbox"
                                :checked="isAllSelected"
                                :indeterminate.prop="isIndeterminate"
                                @change="toggleSelectAll"
                                class="w-4 h-4 rounded border-gray-300 dark:border-gray-600 text-primary focus:ring-primary bg-white dark:bg-gray-800 cursor-pointer"
                            />
                            <span>Select all on page</span>
                        </label>
                        <span class="text-[11px] font-medium text-gray-500 dark:text-gray-400">
                            {{ products.total || 0 }} total
                        </span>
                    </div>

                    <!-- Product Cards -->
                    <div v-if="products.data?.length" class="divide-y divide-gray-100 dark:divide-gray-700">
                        <div
                            v-for="p in products.data"
                            :key="'mobile-' + p.id"
                            class="p-3.5 sm:p-4 space-y-3 transition"
                            :class="selectedIds.includes(p.id) ? 'bg-primary-soft' : ''"
                        >
                            <!-- Top Row: Checkbox, Thumbnail, Title & Status -->
                            <div class="flex items-start gap-3">
                                <input
                                    type="checkbox"
                                    :checked="selectedIds.includes(p.id)"
                                    @change="toggleSelect(p.id)"
                                    class="mt-1 w-4 h-4 rounded border-gray-300 dark:border-gray-600 text-primary focus:ring-primary bg-white dark:bg-gray-800 cursor-pointer shrink-0"
                                />
                                <img
                                    :src="p.image ? '/storage/' + p.image : 'https://placehold.co/60x60'"
                                    class="w-14 h-14 rounded-lg object-cover border dark:border-gray-600 shrink-0"
                                />
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-start justify-between gap-2">
                                        <h3 class="font-bold text-sm text-gray-900 dark:text-white leading-snug line-clamp-2">
                                            {{ p.name }}
                                        </h3>
                                        <span
                                            class="text-[10px] px-2 py-0.5 rounded-full font-bold shrink-0"
                                            :class="p.status ? 'theme-primary-badge' : 'bg-gray-100 dark:bg-gray-700 text-gray-500 dark:text-gray-400'"
                                        >
                                            {{ p.status ? 'Active' : 'Inactive' }}
                                        </span>
                                    </div>
                                    <div class="text-[11px] text-gray-400 font-mono truncate mt-0.5">
                                        {{ p.url_key || p.sku || '—' }}
                                    </div>
                                    <!-- Badges Row -->
                                    <div class="flex flex-wrap items-center gap-1.5 mt-1.5">
                                        <span v-if="p.inventory_source === 'pos'" class="text-[10px] font-bold px-1.5 py-0.5 rounded theme-primary-badge">
                                            POS #{{ p.pos_item_id }}
                                        </span>
                                        <span v-if="p.pos_sync_status === 'missing_pos_item'" class="text-[10px] font-bold px-1.5 py-0.5 rounded bg-rose-100 text-rose-700">
                                            Missing in POS
                                        </span>
                                        <span v-if="p.category?.name" class="text-[10px] bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 px-2 py-0.5 rounded-full font-medium">
                                            {{ p.category.name }}
                                        </span>
                                        <span v-if="p.brand?.name" class="inline-flex items-center gap-1 text-[10px] bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 px-2 py-0.5 rounded-full font-medium">
                                            <img v-if="p.brand.logo_url" :src="p.brand.logo_url" class="w-3 h-3 rounded-full object-contain" />
                                            {{ p.brand.name }}
                                        </span>
                                        <span v-if="p.is_new" class="text-[10px] bg-green-100 text-green-700 px-1.5 py-0.5 rounded font-bold">NEW</span>
                                        <span v-if="p.is_featured" class="text-[10px] bg-yellow-100 text-yellow-700 px-1.5 py-0.5 rounded font-bold">★ FEAT</span>
                                    </div>
                                </div>
                            </div>

                            <!-- Middle Row: Pricing & Stock Grid -->
                            <div class="grid grid-cols-2 gap-2.5 bg-gray-50 dark:bg-gray-900/40 rounded-lg p-2.5 border border-gray-100 dark:border-gray-700/60">
                                <div>
                                    <div class="text-[10px] uppercase font-bold text-gray-400 tracking-wide">Pricing</div>
                                    <div class="font-bold text-sm text-gray-900 dark:text-white mt-0.5">₦{{ parseFloat(p.price).toLocaleString() }}</div>
                                    <div class="text-[11px] text-gray-500 dark:text-gray-400">
                                        Cost: <span class="font-semibold text-gray-700 dark:text-gray-300">₦{{ getEffectiveCostPrice(p).toLocaleString() }}</span>
                                    </div>
                                    <div v-if="p.discount_price" class="text-[11px] text-red-400 line-through">₦{{ parseFloat(p.discount_price).toLocaleString() }}</div>
                                    <div v-if="p.special_price" class="text-[11px] text-secondary font-semibold">Special: ₦{{ parseFloat(p.special_price).toLocaleString() }}</div>
                                </div>
                                <div>
                                    <div class="text-[10px] uppercase font-bold text-gray-400 tracking-wide">Stock</div>
                                    <div
                                        class="text-xs font-bold flex items-center gap-1.5 mt-1"
                                        :class="p.stock > 10 ? 'text-green-600' : (p.stock > 0 ? 'text-yellow-600' : 'text-red-600')"
                                    >
                                        <span
                                            class="w-2 h-2 rounded-full inline-block shrink-0"
                                            :class="p.stock > 10 ? 'bg-green-500' : (p.stock > 0 ? 'bg-yellow-500' : 'bg-red-500')"
                                        ></span>
                                        <span>{{ p.stock > 0 ? `${p.stock} in stock` : 'Out of stock' }}</span>
                                    </div>
                                    <div v-if="$page.props.store_settings?.enable_product_expiry_tracking === '1' && p.expiry_date" class="mt-1">
                                        <span v-if="p.expiry_status === 'expired'" class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">
                                            🔴 Expired: {{ p.expiry_date.substring(0, 10) }}
                                        </span>
                                        <span v-else-if="p.expiry_status === 'expiring_soon'" class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-950/60 dark:text-amber-300">
                                            🟡 Exp: {{ p.days_until_expiry }}d left
                                        </span>
                                        <span v-else class="text-[10px] text-gray-400 dark:text-gray-500 block">
                                            Exp: {{ p.expiry_date.substring(0, 10) }}
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <!-- Bottom Row: Touch-friendly Actions -->
                            <div class="flex items-center gap-2 pt-0.5">
                                <button
                                    v-if="p.inventory_source === 'ecommerce'"
                                    type="button"
                                    @click="openStockAdjustModal(p)"
                                    class="flex-1 py-2 px-2.5 rounded-lg text-xs font-semibold text-emerald-700 dark:text-emerald-300 bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800 hover:bg-emerald-100 transition text-center cursor-pointer"
                                >
                                    Adjust Stock
                                </button>
                                <Link
                                    :href="getEditProductUrl(p.id)"
                                    class="flex-1 py-2 px-2.5 rounded-lg text-xs font-semibold text-primary bg-primary-soft border border-primary/20 hover:opacity-90 transition text-center cursor-pointer"
                                >
                                    Edit
                                </Link>
                                <button
                                    type="button"
                                    @click="deleteProduct(p.id)"
                                    class="py-2 px-3 rounded-lg text-xs font-semibold text-red-600 dark:text-red-400 bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800 hover:bg-red-100 transition text-center cursor-pointer"
                                >
                                    Delete
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Mobile Empty State -->
                    <div v-else class="px-6 py-12 text-center text-sm text-gray-400">
                        No products yet. Click "Add Product" to get started.
                    </div>
                </div>

                <!-- Desktop Table View (>= lg) -->
                <div class="hidden lg:block overflow-x-auto">
                    <table class="w-full text-left min-w-[800px]">
                        <thead class="bg-gray-50 dark:bg-gray-900/50 border-b dark:border-gray-700 text-xs text-gray-500 uppercase">
                            <tr>
                                <th class="w-10 px-4 py-3 text-center">
                                    <input
                                        type="checkbox"
                                        :checked="isAllSelected"
                                        :indeterminate.prop="isIndeterminate"
                                        @change="toggleSelectAll"
                                        class="w-4 h-4 rounded border-gray-300 dark:border-gray-600 text-primary focus:ring-primary bg-white dark:bg-gray-800 cursor-pointer"
                                        title="Select all products on this page"
                                    />
                                </th>
                                <th class="px-5 py-3 font-semibold">
                                    <button type="button" @click="toggleSort('name')" class="group inline-flex items-center gap-1.5 uppercase hover:text-gray-900 dark:hover:text-white focus:outline-none transition">
                                        <span :class="{'text-primary font-bold': filterSort === 'name_asc' || filterSort === 'name_desc'}">Product</span>
                                        <span class="text-xs">
                                            <span v-if="filterSort === 'name_asc'" class="text-primary font-bold">▲</span>
                                            <span v-else-if="filterSort === 'name_desc'" class="text-primary font-bold">▼</span>
                                            <span v-else class="text-gray-300 dark:text-gray-600 group-hover:text-gray-400">⇅</span>
                                        </span>
                                    </button>
                                </th>
                                <th class="px-5 py-3 font-semibold">Category</th>
                                <th class="px-5 py-3 font-semibold">Brand</th>
                                <th class="px-5 py-3 font-semibold">
                                    <button type="button" @click="toggleSort('price')" class="group inline-flex items-center gap-1.5 uppercase hover:text-gray-900 dark:hover:text-white focus:outline-none transition">
                                        <span :class="{'text-primary font-bold': filterSort === 'price_asc' || filterSort === 'price_desc'}">Pricing</span>
                                        <span class="text-xs">
                                            <span v-if="filterSort === 'price_asc'" class="text-primary font-bold">▲</span>
                                            <span v-else-if="filterSort === 'price_desc'" class="text-primary font-bold">▼</span>
                                            <span v-else class="text-gray-300 dark:text-gray-600 group-hover:text-gray-400">⇅</span>
                                        </span>
                                    </button>
                                </th>
                                <th class="px-5 py-3 font-semibold">
                                    <button type="button" @click="toggleSort('stock')" class="group inline-flex items-center gap-1.5 uppercase hover:text-gray-900 dark:hover:text-white focus:outline-none transition">
                                        <span :class="{'text-primary font-bold': filterSort === 'qty_desc' || filterSort === 'qty_asc'}">Stock</span>
                                        <span class="text-xs">
                                            <span v-if="filterSort === 'qty_desc'" class="text-primary font-bold">▼</span>
                                            <span v-else-if="filterSort === 'qty_asc'" class="text-primary font-bold">▲</span>
                                            <span v-else class="text-gray-300 dark:text-gray-600 group-hover:text-gray-400">⇅</span>
                                        </span>
                                    </button>
                                </th>
                                <th class="px-5 py-3 font-semibold">Flags</th>
                                <th class="px-5 py-3 font-semibold text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                            <tr v-for="p in products.data" :key="p.id" 
                                class="hover:bg-gray-50 dark:hover:bg-gray-700/60 transition"
                                :class="selectedIds.includes(p.id) ? 'bg-primary-soft' : ''">
                                <td class="px-4 py-3 text-center" @click.stop>
                                    <input
                                        type="checkbox"
                                        :checked="selectedIds.includes(p.id)"
                                        @change="toggleSelect(p.id)"
                                        class="w-4 h-4 rounded border-gray-300 dark:border-gray-600 text-primary focus:ring-primary bg-white dark:bg-gray-800 cursor-pointer"
                                    />
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex items-center gap-3">
                                        <img :src="p.image ? '/storage/'+p.image : 'https://placehold.co/60x60'" class="w-11 h-11 rounded-lg object-cover border dark:border-gray-600 flex-shrink-0"/>
                                        <div>
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-semibold line-clamp-1 text-gray-900 dark:text-white">{{ p.name }}</span>
                                                <span v-if="p.inventory_source === 'pos'" class="text-[10px] font-bold px-1.5 py-0.2 rounded theme-primary-badge">
                                                    POS #{{ p.pos_item_id }}
                                                </span>
                                                <span v-if="p.pos_sync_status === 'missing_pos_item'" class="text-[10px] font-bold px-1.5 py-0.2 rounded bg-rose-100 text-rose-700">
                                                    Missing in POS
                                                </span>
                                            </div>
                                            <div class="text-xs text-gray-400 font-mono mt-0.5">{{ p.url_key || p.sku || '—' }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-5 py-3">
                                    <span class="text-xs theme-primary-badge px-2 py-0.5 rounded-full font-medium">{{ p.category?.name }}</span>
                                </td>
                                <td class="px-5 py-3">
                                    <span v-if="p.brand?.name" class="inline-flex items-center gap-1.5 text-xs bg-gray-100 dark:bg-gray-700 text-gray-800 dark:text-gray-200 px-2.5 py-0.5 rounded-full font-medium">
                                        <img v-if="p.brand.logo_url" :src="p.brand.logo_url" class="w-3.5 h-3.5 rounded-full object-contain" />
                                        {{ p.brand.name }}
                                    </span>
                                    <span v-else class="text-xs text-gray-400">—</span>
                                </td>
                                <td class="px-5 py-3">
                                    <div class="font-bold text-gray-900 dark:text-white">₦{{ parseFloat(p.price).toLocaleString() }}</div>
                                    <div class="text-xs text-gray-500 dark:text-gray-400">
                                        Cost: <span class="font-semibold text-gray-700 dark:text-gray-300">₦{{ getEffectiveCostPrice(p).toLocaleString() }}</span>
                                    </div>
                                    <div v-if="p.discount_price" class="text-xs text-red-400 line-through">₦{{ parseFloat(p.discount_price).toLocaleString() }}</div>
                                    <div v-if="p.special_price" class="text-xs text-secondary font-semibold">Special: ₦{{ parseFloat(p.special_price).toLocaleString() }}</div>
                                </td>
                                <td class="px-5 py-3">
                                    <span class="text-sm font-bold flex items-center gap-1.5"
                                        :class="p.stock > 10 ? 'text-green-600' : (p.stock > 0 ? 'text-yellow-600' : 'text-red-600')">
                                        <span class="w-2 h-2 rounded-full inline-block"
                                            :class="p.stock > 10 ? 'bg-green-500' : (p.stock > 0 ? 'bg-yellow-500' : 'bg-red-500')"></span>
                                        {{ p.stock > 0 ? `${p.stock} in stock` : 'Out of stock' }}
                                    </span>
                                    <div v-if="$page.props.store_settings?.enable_product_expiry_tracking === '1' && p.expiry_date" class="mt-1">
                                        <span v-if="p.expiry_status === 'expired'" class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300">
                                            <span>🔴</span> Expired: {{ p.expiry_date.substring(0, 10) }}
                                        </span>
                                        <span v-else-if="p.expiry_status === 'expiring_soon'" class="inline-flex items-center gap-1 text-[10px] font-bold px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 dark:bg-amber-950/60 dark:text-amber-300">
                                            <span>🟡</span> Exp: {{ p.days_until_expiry }}d left
                                        </span>
                                        <span v-else class="text-[10px] text-gray-400 dark:text-gray-500 block">
                                            Exp: {{ p.expiry_date.substring(0, 10) }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-5 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <span v-if="p.is_new" class="text-[10px] bg-green-100 text-green-700 px-1.5 py-0.5 rounded font-bold">NEW</span>
                                        <span v-if="p.is_featured" class="text-[10px] bg-yellow-100 text-yellow-700 px-1.5 py-0.5 rounded font-bold">★ FEAT</span>
                                        <span class="text-[10px] px-1.5 py-0.5 rounded font-bold"
                                            :class="p.status ? 'theme-primary-badge' : 'bg-gray-100 text-gray-500'">
                                            {{ p.status ? 'Active' : 'Inactive' }}
                                        </span>
                                    </div>
                                </td>
                                <td class="px-5 py-3 text-right whitespace-nowrap">
                                    <button
                                        v-if="p.inventory_source === 'ecommerce'"
                                        @click="openStockAdjustModal(p)"
                                        class="text-emerald-600 hover:text-emerald-800 dark:text-emerald-400 font-semibold text-xs mr-3 transition-colors"
                                        title="Adjust manual inventory count"
                                    >
                                        Adjust Stock
                                    </button>
                                    <Link :href="getEditProductUrl(p.id)" class="text-primary hover:opacity-80 font-semibold text-sm mr-3">Edit</Link>
                                    <button @click="deleteProduct(p.id)" class="text-red-500 hover:text-red-700 font-medium text-sm">Delete</button>
                                </td>
                            </tr>
                            <tr v-if="!products.data?.length">
                                <td colspan="8" class="px-6 py-12 text-center text-gray-400">No products yet. Click "Add Product" to get started.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="px-5 py-3 border-t dark:border-gray-700 flex flex-col sm:flex-row items-center justify-between gap-4">
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        Showing <span class="font-semibold text-gray-700 dark:text-gray-200">{{ products.from || 0 }}</span> to <span class="font-semibold text-gray-700 dark:text-gray-200">{{ products.to || 0 }}</span> of <span class="font-semibold text-gray-700 dark:text-gray-200">{{ products.total || 0 }}</span> products
                        <span v-if="perPage === 'all'" class="ml-2 inline-flex items-center px-2 py-0.5 rounded text-[10px] font-semibold theme-primary-badge">
                            Showing All Records
                        </span>
                    </div>
                    <Pagination v-if="products.data?.length" :paginator="products"/>
                </div>
            </div>


            <!-- ── Bulk Change Category Modal ──────────────── -->
            <div v-if="showBulkCategoryModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-md w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">📁</span>
                            <h3 class="font-bold text-lg text-gray-900 dark:text-white">Change Category</h3>
                        </div>
                        <button @click="showBulkCategoryModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Assign <span class="font-bold text-primary">{{ selectedIds.length }}</span> selected product(s) to a new category:
                    </p>
                    <div>
                        <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Target Category</label>
                        <select v-model="targetCategoryId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                            <option value="" disabled>Select target category...</option>
                            <template v-for="parent in categories" :key="parent.id">
                                <optgroup v-if="parent.children?.length" :label="parent.name">
                                    <option :value="parent.id">{{ parent.name }} (Parent)</option>
                                    <option v-for="sub in parent.children" :key="sub.id" :value="sub.id">↳ {{ sub.name }}</option>
                                </optgroup>
                                <option v-else :value="parent.id">{{ parent.name }}</option>
                            </template>
                        </select>
                    </div>
                    <div class="flex items-center justify-end gap-2.5 pt-3">
                        <button
                            type="button"
                            @click="showBulkCategoryModal = false"
                            class="px-4 py-2 rounded-lg border dark:border-gray-600 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="submitBulkCategory"
                            :disabled="!targetCategoryId || bulkProcessing"
                            class="px-5 py-2 rounded-lg bg-primary hover:bg-primary-dark text-white text-sm font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5"
                        >
                            <svg v-if="bulkProcessing" class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            Apply Category
                        </button>
                    </div>
                </div>
            </div>

            <!-- ── Bulk Set Brand Modal ────────────────────── -->
            <div v-if="showBulkBrandModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-md w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">🏷️</span>
                            <h3 class="font-bold text-lg text-gray-900 dark:text-white">Set Brand</h3>
                        </div>
                        <button @click="showBulkBrandModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Assign or clear brand for <span class="font-bold text-primary">{{ selectedIds.length }}</span> selected product(s):
                    </p>
                    <div>
                        <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Target Brand</label>
                        <select v-model="targetBrandId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-3 py-2 text-sm focus:ring-primary focus:border-primary">
                            <option value="" disabled>Select brand action...</option>
                            <option value="none">— Remove Brand (Set None) —</option>
                            <option v-for="b in localBrands" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                    </div>
                    <div class="flex items-center justify-end gap-2.5 pt-3">
                        <button
                            type="button"
                            @click="showBulkBrandModal = false"
                            class="px-4 py-2 rounded-lg border dark:border-gray-600 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="submitBulkBrand"
                            :disabled="!targetBrandId || bulkProcessing"
                            class="px-5 py-2 rounded-lg bg-primary hover:bg-primary-dark text-white text-sm font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5"
                        >
                            <svg v-if="bulkProcessing" class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            Apply Brand
                        </button>
                    </div>
                </div>
            </div>

            <!-- ── Bulk Adjust Price Modal ─────────────────── -->
            <div v-if="showBulkPriceModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-md w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">💰</span>
                            <h3 class="font-bold text-lg text-gray-900 dark:text-white">Adjust Prices</h3>
                        </div>
                        <button @click="showBulkPriceModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Quickly update prices across <span class="font-bold text-primary">{{ selectedIds.length }}</span> selected product(s):
                    </p>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Action</label>
                            <select v-model="bulkPriceOperation" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-3 py-2 text-sm focus:ring-primary">
                                <option value="increase">Increase (+)</option>
                                <option value="decrease">Decrease (-)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Type</label>
                            <select v-model="bulkPriceType" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-3 py-2 text-sm focus:ring-primary">
                                <option value="percentage">Percentage (%)</option>
                                <option value="fixed">Fixed Amount (₦)</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Amount {{ bulkPriceType === 'percentage' ? '(%)' : '(₦)' }}</label>
                        <input
                            v-model.number="bulkPriceAmount"
                            type="number"
                            min="0"
                            step="any"
                            placeholder="e.g. 10"
                            class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white px-3 py-2 text-sm focus:ring-primary"
                        />
                    </div>
                    <div class="flex items-center justify-end gap-2.5 pt-3">
                        <button
                            type="button"
                            @click="showBulkPriceModal = false"
                            class="px-4 py-2 rounded-lg border dark:border-gray-600 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="submitBulkPrice"
                            :disabled="!bulkPriceAmount || bulkPriceAmount <= 0 || bulkProcessing"
                            class="px-5 py-2 rounded-lg bg-primary hover:bg-primary-dark text-white text-sm font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5"
                        >
                            <svg v-if="bulkProcessing" class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            Apply Price Adjustment
                        </button>
                    </div>
                </div>
            </div>

            <!-- ── Bulk Delete Modal ───────────────────────── -->
            <div v-if="showBulkDeleteModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-md w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">⚠️</span>
                            <h3 class="font-bold text-lg text-gray-900 dark:text-white">Delete Products</h3>
                        </div>
                        <button @click="showBulkDeleteModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>
                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Are you sure you want to delete <span class="font-bold text-red-600">{{ selectedIds.length }}</span> selected product(s)?
                    </p>
                    <p class="text-xs text-gray-500 bg-red-50 dark:bg-red-950/40 p-3 rounded-lg border border-red-200 dark:border-red-900/60 text-red-700 dark:text-red-400">
                        This action cannot be undone. Any linked POS items will have their mapping status reset to unmapped.
                    </p>
                    <div class="flex items-center justify-end gap-2.5 pt-3">
                        <button
                            type="button"
                            @click="showBulkDeleteModal = false"
                            class="px-4 py-2 rounded-lg border dark:border-gray-600 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="submitBulkDelete"
                            :disabled="bulkProcessing"
                            class="px-5 py-2 rounded-lg bg-red-600 hover:bg-red-700 text-white text-sm font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5"
                        >
                            <svg v-if="bulkProcessing" class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            Yes, Delete {{ selectedIds.length }} Product(s)
                        </button>
                    </div>
                </div>
            </div>

            <!-- ── Bulk Move to Ecommerce Modal ───────────────────────── -->
            <div v-if="showBulkMoveToEcommerceModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-lg w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">📦</span>
                            <h3 class="font-bold text-lg text-gray-900 dark:text-white">Move to Ecommerce Only</h3>
                        </div>
                        <button @click="showBulkMoveToEcommerceModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>

                    <p class="text-sm text-gray-600 dark:text-gray-300">
                        Are you sure you want to move <span class="font-bold text-primary">{{ selectedPosProducts.length }}</span> POS-linked product(s) to Ecommerce Only?
                    </p>

                    <div v-if="selectedIds.length > selectedPosProducts.length" class="text-xs text-amber-700 dark:text-amber-400 bg-amber-50 dark:bg-amber-950/40 p-3 rounded-lg border border-amber-200 dark:border-amber-900/60 flex items-start gap-2">
                        <span>ℹ️</span>
                        <span>You selected {{ selectedIds.length }} total products. The <strong>{{ selectedIds.length - selectedPosProducts.length }}</strong> product(s) already marked as Ecommerce Only will remain unaffected.</span>
                    </div>

                    <div class="space-y-2.5 text-xs text-gray-600 dark:text-gray-300 bg-gray-50 dark:bg-gray-700/50 p-3.5 rounded-xl border border-gray-200 dark:border-gray-700">
                        <div class="flex items-start gap-2">
                            <span class="text-emerald-500 font-bold">✓</span>
                            <span><strong>Price & Stock Retained:</strong> Current selling price, cost price, and stock levels will be retained as baseline numbers and become directly editable here.</span>
                        </div>
                        <div class="flex items-start gap-2">
                            <span class="text-indigo-500 font-bold">✓</span>
                            <span><strong>POS Sync Disconnected:</strong> These items will no longer receive price or inventory overrides from POS branch sync.</span>
                        </div>
                        <div class="flex items-start gap-2">
                            <span class="text-purple-500 font-bold">✓</span>
                            <span><strong>POS Lock Released:</strong> Deletion protection mappings on the POS branch app will be unmapped and released immediately.</span>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2.5 pt-3 border-t dark:border-gray-700">
                        <button
                            type="button"
                            @click="showBulkMoveToEcommerceModal = false"
                            class="px-4 py-2 rounded-lg border dark:border-gray-600 text-sm font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition cursor-pointer"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="submitBulkMoveToEcommerce"
                            :disabled="bulkProcessing || selectedPosProducts.length === 0"
                            class="px-5 py-2 rounded-lg bg-primary hover:bg-primary-dark text-white text-sm font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5 cursor-pointer"
                        >
                            <svg v-if="bulkProcessing" class="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                            Yes, Move {{ selectedPosProducts.length }} Product(s)
                        </button>
                    </div>
                </div>
            </div>

            <!-- ── Stock Adjustment Modal (Ecommerce Only) ─────────────── -->
            <div v-if="showStockAdjustModal" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-md w-full p-6 border dark:border-gray-700 space-y-4">
                    <div class="flex items-center justify-between pb-3 border-b dark:border-gray-700">
                        <div class="flex items-center gap-2">
                            <span class="text-xl">📦</span>
                            <div>
                                <h3 class="font-bold text-base text-gray-900 dark:text-white leading-tight">Adjust Stock</h3>
                                <p class="text-xs text-primary font-medium truncate max-w-xs">{{ adjustingProduct?.name }}</p>
                            </div>
                        </div>
                        <button @click="closeStockAdjustModal" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg">✕</button>
                    </div>

                    <!-- Current Stock Display -->
                    <div class="p-3 bg-gray-50 dark:bg-gray-900 rounded-xl border border-gray-200 dark:border-gray-700 flex items-center justify-between text-xs">
                        <span class="text-gray-500 font-semibold uppercase">Current Stock:</span>
                        <span class="font-bold font-mono text-sm text-gray-900 dark:text-white">
                            {{ adjustingProduct?.stock }} units
                        </span>
                    </div>

                    <form @submit.prevent="submitStockAdjustment" class="space-y-4 text-sm">
                        <!-- Mode Selector (Add / Subtract / Set) -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 dark:text-gray-300 uppercase mb-1.5">Adjustment Action</label>
                            <div class="grid grid-cols-3 gap-2">
                                <button
                                    type="button"
                                    @click="stockAdjustForm.mode = 'add'"
                                    :class="[
                                        'py-2 px-3 text-xs font-bold rounded-xl border transition-all text-center',
                                        stockAdjustForm.mode === 'add'
                                            ? 'bg-emerald-50 dark:bg-emerald-950/40 text-emerald-700 dark:text-emerald-300 border-emerald-500 shadow-xs'
                                            : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700'
                                    ]"
                                >
                                    + Add Stock
                                </button>
                                <button
                                    type="button"
                                    @click="stockAdjustForm.mode = 'subtract'"
                                    :class="[
                                        'py-2 px-3 text-xs font-bold rounded-xl border transition-all text-center',
                                        stockAdjustForm.mode === 'subtract'
                                            ? 'bg-rose-50 dark:bg-rose-950/40 text-rose-700 dark:text-rose-300 border-rose-500 shadow-xs'
                                            : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700'
                                    ]"
                                >
                                    - Subtract
                                </button>
                                <button
                                    type="button"
                                    @click="stockAdjustForm.mode = 'set'"
                                    :class="[
                                        'py-2 px-3 text-xs font-bold rounded-xl border transition-all text-center',
                                        stockAdjustForm.mode === 'set'
                                            ? 'bg-primary/10 text-primary border-primary shadow-xs'
                                            : 'border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700'
                                    ]"
                                >
                                    = Set Exact
                                </button>
                            </div>
                        </div>

                        <!-- Quantity input -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 dark:text-gray-300 uppercase mb-1">
                                {{ stockAdjustForm.mode === 'set' ? 'New Exact Stock Level' : 'Quantity to ' + stockAdjustForm.mode }}
                            </label>
                            <input
                                v-model.number="stockAdjustForm.quantity"
                                type="number"
                                :min="stockAdjustForm.mode === 'set' ? 0 : 1"
                                required
                                class="w-full text-sm font-mono bg-gray-50 dark:bg-gray-900 border border-gray-300 dark:border-gray-700 rounded-xl px-3 py-2 text-gray-900 dark:text-gray-100"
                            />
                        </div>

                        <!-- Result Preview -->
                        <div class="text-xs text-gray-500 flex items-center justify-between font-mono">
                            <span>Projected Balance:</span>
                            <span class="font-bold text-primary">
                                {{ stockAdjustForm.mode === 'add' ? (adjustingProduct?.stock + (stockAdjustForm.quantity || 0)) : (stockAdjustForm.mode === 'subtract' ? Math.max(0, adjustingProduct?.stock - (stockAdjustForm.quantity || 0)) : stockAdjustForm.quantity) }} units
                            </span>
                        </div>

                        <!-- Reason dropdown -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 dark:text-gray-300 uppercase mb-1">Reason / Event</label>
                            <select
                                v-model="stockAdjustForm.reason"
                                required
                                class="w-full text-xs bg-gray-50 dark:bg-gray-900 border border-gray-300 dark:border-gray-700 rounded-xl px-3 py-2 text-gray-900 dark:text-gray-100"
                            >
                                <option value="Physical Stock Audit / Recount">Physical Stock Audit / Recount</option>
                                <option value="Damaged Goods / Broken">Damaged Goods / Broken</option>
                                <option value="Expired / Spoilage">Expired / Spoilage</option>
                                <option value="Loss / Theft / Shrinkage">Loss / Theft / Shrinkage</option>
                                <option value="Internal Store Use / Marketing Samples">Internal Store Use / Marketing Samples</option>
                                <option value="Customer Return (Manual)">Customer Return (Manual)</option>
                                <option value="Found Extra Warehouse Stock">Found Extra Warehouse Stock</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>

                        <!-- Notes memo -->
                        <div>
                            <label class="block text-xs font-bold text-gray-700 dark:text-gray-300 uppercase mb-1">Notes / Explanation</label>
                            <textarea
                                v-model="stockAdjustForm.notes"
                                rows="2"
                                placeholder="Optional details for ledger tracking..."
                                class="w-full text-xs bg-gray-50 dark:bg-gray-900 border border-gray-300 dark:border-gray-700 rounded-xl p-2.5 text-gray-900 dark:text-gray-100 placeholder-gray-400"
                            ></textarea>
                        </div>

                        <div class="flex items-center justify-end gap-2.5 pt-2 border-t dark:border-gray-700">
                            <button
                                type="button"
                                @click="closeStockAdjustModal"
                                class="px-4 py-2 rounded-xl border dark:border-gray-600 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 transition"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                :disabled="stockAdjustForm.processing"
                                class="px-5 py-2 rounded-xl bg-primary hover:bg-primary-dark text-white text-xs font-bold shadow-sm transition disabled:opacity-50 flex items-center gap-1.5"
                            >
                                <svg v-if="stockAdjustForm.processing" class="animate-spin h-3.5 w-3.5 text-white" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path></svg>
                                Save Adjustment
                            </button>
                        </div>
                    </form>
                </div>
            </div>


            <!-- ── CSV Import Modal ──────────────────────────────────────── -->
            <div v-if="showImportModal" class="fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-4 bg-black/60 backdrop-blur-xs">
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl max-w-lg w-full max-h-[88vh] flex flex-col border border-gray-200 dark:border-gray-700 overflow-hidden animate-in fade-in zoom-in duration-150">
                    <!-- Modal Header (Fixed) -->
                    <div class="p-4 sm:px-5 sm:py-3.5 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between shrink-0 bg-gray-50/70 dark:bg-gray-800/80">
                        <div class="flex items-center gap-2.5">
                            <div class="w-8 h-8 rounded-lg bg-blue-100 dark:bg-blue-900/40 text-blue-600 dark:text-blue-400 flex items-center justify-center text-base">
                                📥
                            </div>
                            <div>
                                <h3 class="text-base font-bold text-gray-900 dark:text-white leading-tight">Import Products (CSV)</h3>
                                <p class="text-[11px] text-gray-500 dark:text-gray-400">Upload CSV to create or bulk-update catalog items</p>
                            </div>
                        </div>
                        <button @click="showImportModal = false" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 text-lg font-bold p-1 rounded-md hover:bg-gray-100 dark:hover:bg-gray-700 transition cursor-pointer leading-none">
                            ✕
                        </button>
                    </div>

                    <!-- Modal Body (Scrollable if height constrained) -->
                    <form @submit.prevent="submitImport" class="flex flex-col flex-1 min-h-0 overflow-hidden">
                        <div class="p-4 sm:p-5 overflow-y-auto space-y-3.5 flex-1 text-left">
                            <!-- Mode Selection -->
                            <div>
                                <label class="block text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-1.5">Import Target Source</label>
                                <div class="grid grid-cols-3 gap-2">
                                    <label
                                        class="flex flex-col items-center justify-center p-2 rounded-xl border text-center cursor-pointer transition select-none"
                                        :class="importForm.import_mode === 'both' ? 'border-primary bg-primary-soft text-primary ring-2 ring-primary/20' : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-600'"
                                    >
                                        <input type="radio" value="both" v-model="importForm.import_mode" class="sr-only" />
                                        <span class="text-base mb-0.5">📦</span>
                                        <span class="text-xs font-bold leading-tight">Both (All)</span>
                                        <span class="text-[10px] text-gray-400 leading-tight">Auto-detect</span>
                                    </label>

                                    <label
                                        class="flex flex-col items-center justify-center p-2 rounded-xl border text-center cursor-pointer transition select-none"
                                        :class="importForm.import_mode === 'ecommerce' ? 'border-blue-500 bg-blue-50 dark:bg-blue-950/30 text-blue-600 dark:text-blue-400 ring-2 ring-blue-500/20' : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-600'"
                                    >
                                        <input type="radio" value="ecommerce" v-model="importForm.import_mode" class="sr-only" />
                                        <span class="text-base mb-0.5">🌐</span>
                                        <span class="text-xs font-bold leading-tight">Ecommerce Only</span>
                                        <span class="text-[10px] text-gray-400 leading-tight">Online items</span>
                                    </label>

                                    <label
                                        class="flex flex-col items-center justify-center p-2 rounded-xl border text-center cursor-pointer transition select-none"
                                        :class="importForm.import_mode === 'pos' ? 'border-purple-500 bg-purple-50 dark:bg-purple-950/30 text-purple-600 dark:text-purple-400 ring-2 ring-purple-500/20' : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-600'"
                                    >
                                        <input type="radio" value="pos" v-model="importForm.import_mode" class="sr-only" />
                                        <span class="text-base mb-0.5">🏬</span>
                                        <span class="text-xs font-bold leading-tight">POS Only</span>
                                        <span class="text-[10px] text-gray-400 leading-tight">Branch items</span>
                                    </label>
                                </div>
                            </div>

                            <!-- Notice on POS Availability -->
                            <div class="p-2.5 bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800/60 rounded-xl text-xs text-amber-800 dark:text-amber-300 flex items-start gap-2">
                                <span class="text-sm shrink-0 mt-0.5">ℹ️</span>
                                <div class="text-[11px] leading-relaxed">
                                    <strong>POS items availability:</strong> Any POS product whose <code class="font-mono bg-amber-100 dark:bg-amber-900/50 px-1 py-0.5 rounded text-[10px]">POS Item ID</code> is missing or not found in the connected POS branch will be <strong>safely skipped</strong> and reported in the notification summary.
                                </div>
                            </div>

                            <!-- File Upload Area (Compact) -->
                            <div>
                                <label class="block text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 mb-1">Select CSV File *</label>
                                <div class="p-4 border-2 border-gray-300 dark:border-gray-600 border-dashed rounded-xl hover:border-primary dark:hover:border-primary transition bg-gray-50/60 dark:bg-gray-900/30 text-center">
                                    <svg class="mx-auto h-7 w-7 text-gray-400 mb-1" stroke="currentColor" fill="none" viewBox="0 0 48 48">
                                        <path d="M28 8H12a4 4 0 00-4 4v20m32-12v8m0 0v8a4 4 0 01-4 4H12a4 4 0 01-4-4v-4m32-4l-3.172-3.172a4 4 0 00-5.656 0L28 28M8 32l9.172-9.172a4 4 0 015.656 0L28 28m0 0l4 4m4-24h8m-4-4v8m-12 4h.02" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    </svg>
                                    <div class="flex text-xs text-gray-600 dark:text-gray-400 justify-center items-center gap-1">
                                        <label class="relative cursor-pointer rounded font-bold text-primary hover:opacity-80">
                                            <span>Click to choose CSV</span>
                                            <input ref="importFileRef" type="file" accept=".csv,text/csv,text/plain" @change="handleImportFileChange" class="sr-only" required />
                                        </label>
                                        <span>or drag & drop</span>
                                    </div>
                                    <p class="text-xs text-emerald-600 dark:text-emerald-400 font-mono font-bold mt-1.5 truncate max-w-sm mx-auto" v-if="importForm.file">
                                        ✓ {{ importForm.file.name }} ({{ Math.round(importForm.file.size / 1024) }} KB)
                                    </p>
                                    <p class="text-[11px] text-gray-400 mt-1" v-else>Supports standard UTF-8 CSV up to 10MB</p>
                                </div>
                            </div>
                        </div>

                        <!-- Modal Footer (Fixed at bottom) -->
                        <div class="px-4 py-3 sm:px-5 bg-gray-50/80 dark:bg-gray-800/90 border-t border-gray-200 dark:border-gray-700 flex items-center justify-between shrink-0 gap-2">
                            <a :href="getExportUrl('both')" target="_blank" class="text-xs text-primary hover:underline flex items-center gap-1 font-medium">
                                <span>⬇️ Sample CSV</span>
                            </a>

                            <div class="flex items-center gap-2">
                                <button type="button" @click="showImportModal = false" class="px-3.5 py-1.5 border border-gray-300 dark:border-gray-600 rounded-lg text-xs font-semibold hover:bg-gray-100 dark:hover:bg-gray-700 transition cursor-pointer">
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    :disabled="!importForm.file || importForm.processing"
                                    class="px-4 py-1.5 bg-primary hover:bg-primary-dark text-white rounded-lg text-xs font-bold shadow transition disabled:opacity-50 flex items-center gap-1.5 cursor-pointer"
                                >
                                    <svg v-if="importForm.processing" class="animate-spin -ml-0.5 mr-1.5 h-3.5 w-3.5 text-white" fill="none" viewBox="0 0 24 24">
                                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                                    </svg>
                                    <span>{{ importForm.processing ? 'Importing...' : 'Upload & Import' }}</span>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </AdminLayout>
</template>
