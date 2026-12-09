import { create } from 'zustand';
import { CashierShiftData, type PosWarehouseOption } from '../services/api/posService';
import {
  loadCrmSettings,
  getTierConfig,
  getEffectiveRecipientMode,
  type RecipientMode,
} from '../utils/crmSettings';
import { getEffectiveTaxConfig } from '../services/api/storeSettingsService';

export interface UnitOption {
  unit_name: string;
  factor: number;
  price: number;
}

export interface CartItem {
  product_variant_id: number;
  product_name: string;
  variant_name?: string;
  sku: string;
  unit_price: number;
  base_price?: number;
  quantity: number;
  discount_amount: number;
  subtotal: number;
  unit_name?: string;
  conversion_factor?: number;
  available_units?: UnitOption[];
  note?: string;
}

export interface HeldOrder {
  id: string;
  createdAt: string;
  customerId?: number | null;
  customerName: string;
  recipientId?: number | null;
  recipientName?: string;
  recipientPhone?: string;
  recipientNotes?: string;
  orderNote?: string;
  items: CartItem[];
  totalAmount: number;
}

export interface CustomerRecipientOption {
  id: number;
  name: string;
  phone?: string | null;
  notes?: string | null;
}

export interface CachedCustomer {
  id: number | null;
  customer_code?: string;
  name: string;
  phone: string;
  type: string;
  points: number;
  recipients?: CustomerRecipientOption[];
}

interface PosState {
  // Existing fields
  cart: CartItem[];
  activeShift: CashierShiftData | null;
  selectedCategory: string;
  customerId: number | null;
  customerName: string;
  customerPhone: string;
  customerTier: string;
  customerPoints: number;
  recipientId: number | null;
  recipientName: string;
  recipientPhone: string;
  recipientNotes: string;
  orderNote: string;
  enableRecipients: boolean;
  recipientMode: RecipientMode;
  customerRecipients: any[];
  redeemedPoints: number;
  pointsDiscount: number;
  approvalRequestNumber: string | null;
  setApprovalRequestNumber: (reqNum: string | null) => void;
  disableRounding: boolean;
  setDisableRounding: (disable: boolean) => void;
  activeBranchId: number;
  activeBranchName: string;
  setActiveBranch: (id: number, name: string) => void;
  availableWarehouses: PosWarehouseOption[];
  activeWarehouseId: number | null;
  setAvailableWarehouses: (warehouses: PosWarehouseOption[]) => void;
  setActiveWarehouseId: (id: number | null) => void;
  orderType: 'pos' | 'dine_in' | 'takeaway' | 'delivery';
  selectedTable: { id: number; table_number: string; section: string; capacity: number } | null;
  lastSale: any | null;
  isReceiptModalOpen: boolean;
  isShiftModalOpen: boolean;
  isPaymentModalOpen: boolean;
  isTableModalOpen: boolean;
  posMode: 'standard' | 'quick';
  showProductPhotos: boolean;
  catalogViewMode: 'card' | 'list';
  enableFnbMode: boolean;
  enableMultiUnit: boolean;
  cachedCustomers: CachedCustomer[];
  heldOrders: HeldOrder[];
  isHeldOrdersModalOpen: boolean;

  // Actions
  addItem: (product: {
    product_variant_id: number;
    product_name: string;
    variant_name?: string;
    sku: string;
    price: number;
    barcode?: string;
    category?: string;
    stock_available?: number;
  }) => void;
  updateQuantity: (variantId: number, delta: number) => void;
  setItemQuantity: (variantId: number, quantity: number) => void;
  setItemNote: (variantId: number, note: string) => void;
  updateItemUnit: (variantId: number, unitName: string) => void;
  removeItem: (variantId: number) => void;
  clearCart: () => void;
  removeCustomer: () => void;
  setActiveShift: (shift: CashierShiftData | null) => void;
  setSelectedCategory: (cat: string) => void;
  setCustomerName: (name: string) => void;
  setCustomer: (customer: { id?: number; name: string; phone?: string; type?: string; points?: number }) => void;
  setRecipient: (recipient: { id?: number | null; name: string; phone?: string; notes?: string } | null) => void;
  setCustomerRecipients: (recipients: any[]) => void;
  clearCustomerRecipients: () => void;
  setOrderNote: (note: string) => void;
  setEnableRecipients: (enabled: boolean) => void;
  setRecipientMode: (mode: RecipientMode) => void;
  redeemPoints: (points: number) => void;
  setOrderType: (type: 'pos' | 'dine_in' | 'takeaway' | 'delivery') => void;
  setSelectedTable: (table: { id: number; table_number: string; section: string; capacity: number } | null) => void;
  setLastSale: (sale: any | null) => void;
  setIsReceiptModalOpen: (open: boolean) => void;
  setIsShiftModalOpen: (open: boolean) => void;
  setIsPaymentModalOpen: (open: boolean) => void;
  setIsTableModalOpen: (open: boolean) => void;
  setPosMode: (mode: 'standard' | 'quick') => void;
  setShowProductPhotos: (show: boolean) => void;
  setCatalogViewMode: (mode: 'card' | 'list') => void;
  setEnableFnbMode: (enabled: boolean) => void;
  setEnableMultiUnit: (enabled: boolean) => void;
  syncStorePosSettings: (settings: {
    enable_fnb_mode: boolean;
    enable_multi_unit: boolean;
    recipient_mode: RecipientMode;
  }) => void;
  setCachedCustomers: (customers: CachedCustomer[]) => void;
  addCachedCustomer: (customer: CachedCustomer) => void;
  setIsHeldOrdersModalOpen: (open: boolean) => void;
  holdCurrentOrder: () => boolean;
  recallOrder: (orderId: string) => void;
  removeHeldOrder: (orderId: string) => void;
  applyOrderDiscount: (discountAmount: number) => void;

  // Computed Helpers
  getSubtotal: () => number;
  getTierDiscountAmount: () => number;
  getTotalDiscounts: () => number;
  getTaxAmount: () => number;
  getRoundingAmount: () => number;
  getGrandTotal: () => number;
}

const resolveInitialActiveBranch = (): { id: number; name: string } => {
  if (typeof window === 'undefined') {
    return { id: 0, name: 'Cabang Utama' };
  }
  try {
    const saved = localStorage.getItem('salampos_active_branch');
    if (saved) {
      const parsed = JSON.parse(saved);
      if (parsed?.id && Number(parsed.id) > 0) {
        return { id: Number(parsed.id), name: String(parsed.name || 'Cabang Utama') };
      }
    }
    const userRaw = localStorage.getItem('salampos_user');
    if (userRaw) {
      const user = JSON.parse(userRaw);
      if (user?.branch?.id && Number(user.branch.id) > 0) {
        return { id: Number(user.branch.id), name: String(user.branch.name || 'Cabang Utama') };
      }
      if (user?.branch_id && Number(user.branch_id) > 0) {
        return { id: Number(user.branch_id), name: String(user.branch_name || 'Cabang Utama') };
      }
    }
    const settingsRaw = localStorage.getItem('salampos_store_settings');
    if (settingsRaw) {
      const bundle = JSON.parse(settingsRaw);
      const branches = Array.isArray(bundle?.branches) ? bundle.branches : [];
      const primary =
        branches.find((b: any) => b?.is_main_branch && b?.status === 'active') ||
        branches.find((b: any) => b?.status === 'active') ||
        branches[0];
      if (primary?.id && Number(primary.id) > 0) {
        return { id: Number(primary.id), name: String(primary.name || 'Cabang Utama') };
      }
    }
  } catch {
    // Abaikan kesalahan parsing localStorage
  }
  return { id: 0, name: 'Cabang Utama' };
};

const initialActiveBranch = resolveInitialActiveBranch();

export const usePosStore = create<PosState>((set, get) => ({
  cart: [],
  activeShift: null,
  selectedCategory: 'Semua',
  customerId: null,
  customerName: 'Pelanggan Umum',
  customerPhone: '',
  customerTier: 'Reguler',
  customerPoints: 0,
  recipientId: null,
  recipientName: '',
  recipientPhone: '',
  recipientNotes: '',
  orderNote: '',
  recipientMode: getEffectiveRecipientMode(),
  enableRecipients: getEffectiveRecipientMode() !== 'off',
  redeemedPoints: 0,
  pointsDiscount: 0,
  approvalRequestNumber: null,
  setApprovalRequestNumber: (reqNum) => set({ approvalRequestNumber: reqNum }),
  disableRounding: false,
  setDisableRounding: (disable) => set({ disableRounding: disable }),
  activeBranchId: initialActiveBranch.id,
  activeBranchName: initialActiveBranch.name,
  availableWarehouses: [],
  activeWarehouseId: null,
  setActiveBranch: (id, name) => {
    try {
      if (typeof window !== 'undefined') {
        if (id > 0) {
          localStorage.setItem('salampos_active_branch', JSON.stringify({ id, name }));
        } else {
          localStorage.removeItem('salampos_active_branch');
        }
      }
    } catch {
      // Abaikan error kuota localStorage
    }
    set({
      activeBranchId: id,
      activeBranchName: name,
      availableWarehouses: [],
      activeWarehouseId: null,
    });
  },
  setAvailableWarehouses: (warehouses) => {
    const branchId = get().activeBranchId;
    const currentId = get().activeWarehouseId;
    let savedId: number | null = null;
    try {
      if (typeof window !== 'undefined' && branchId > 0) {
        localStorage.setItem(`salampos_branch_warehouses_${branchId}`, JSON.stringify(warehouses));
        const rawSaved = localStorage.getItem(`salampos_active_warehouse_${branchId}`);
        if (rawSaved) {
          savedId = Number(rawSaved);
        }
      }
    } catch {
      // Abaikan error kuota localStorage
    }

    let nextId: number | null = null;
    if (warehouses.length === 1) {
      nextId = warehouses[0].id;
    } else if (warehouses.length > 1) {
      const candidate = currentId || savedId;
      if (candidate && warehouses.some((w) => w.id === candidate)) {
        nextId = candidate;
      } else {
        // Jangan otomatis memakai gudang default bila ada > 1 pilihan dan kasir belum memilih
        nextId = null;
      }
    }

    set({ availableWarehouses: warehouses, activeWarehouseId: nextId });
  },
  setActiveWarehouseId: (id) => {
    const branchId = get().activeBranchId;
    try {
      if (typeof window !== 'undefined' && branchId > 0) {
        if (id && id > 0) {
          localStorage.setItem(`salampos_active_warehouse_${branchId}`, String(id));
        } else {
          localStorage.removeItem(`salampos_active_warehouse_${branchId}`);
        }
      }
    } catch {
      // Abaikan error kuota localStorage
    }
    set({ activeWarehouseId: id });
  },
  orderType: 'pos',
  selectedTable: null,
  lastSale: null,
  isReceiptModalOpen: false,
  isShiftModalOpen: false,
  isPaymentModalOpen: false,
  isTableModalOpen: false,
  posMode: 'standard',
  showProductPhotos:
    typeof window !== 'undefined' && localStorage.getItem('salampos_show_product_photos') === 'true',
  catalogViewMode:
    typeof window !== 'undefined' && localStorage.getItem('salampos_catalog_view_mode') === 'list'
      ? 'list'
      : 'card',
  enableFnbMode:
    typeof window !== 'undefined' && localStorage.getItem('salampos_enable_fnb_mode') === 'true',
  enableMultiUnit:
    typeof window !== 'undefined' && localStorage.getItem('salampos_enable_multi_unit') === 'true',
  customerRecipients: [],
  cachedCustomers: (() => {
    try {
      const raw = typeof window !== 'undefined' ? localStorage.getItem('salampos_cached_customers') : null;
      return raw ? JSON.parse(raw) : [];
    } catch {
      return [];
    }
  })(),
  heldOrders: [],
  isHeldOrdersModalOpen: false,

  setOrderType: (type) => set({ orderType: type }),
  setSelectedTable: (table) => set({ selectedTable: table }),
  setIsTableModalOpen: (open) => set({ isTableModalOpen: open }),
  setPosMode: (mode) => set({ posMode: mode }),
  setShowProductPhotos: (show) => {
    try {
      localStorage.setItem('salampos_show_product_photos', String(show));
    } catch {
      // ignore storage quota errors
    }
    set({ showProductPhotos: show });
  },
  setCatalogViewMode: (mode) => {
    try {
      localStorage.setItem('salampos_catalog_view_mode', mode);
    } catch {
      // ignore storage quota errors
    }
    set({ catalogViewMode: mode });
  },
  setEnableFnbMode: (enabled) => {
    try {
      localStorage.setItem('salampos_enable_fnb_mode', String(enabled));
    } catch {
      // ignore storage quota errors
    }
    set((state) => ({
      enableFnbMode: enabled,
      orderType: enabled ? state.orderType : 'pos',
      selectedTable: enabled ? state.selectedTable : null,
    }));
  },
  setEnableMultiUnit: (enabled) => {
    try {
      localStorage.setItem('salampos_enable_multi_unit', String(enabled));
    } catch {
      // ignore storage quota errors
    }
    set({ enableMultiUnit: enabled });
  },
  syncStorePosSettings: (settings) => {
    get().setEnableFnbMode(Boolean(settings.enable_fnb_mode));
    get().setEnableMultiUnit(Boolean(settings.enable_multi_unit));
    get().setRecipientMode(settings.recipient_mode || 'optional');
  },
  setCachedCustomers: (customers) => {
    try {
      localStorage.setItem('salampos_cached_customers', JSON.stringify(customers));
    } catch {
      // ignore storage quota errors
    }
    set({ cachedCustomers: customers });
  },
  addCachedCustomer: (customer) => {
    set((state) => {
      const updated = [customer, ...state.cachedCustomers.filter((c) => c.id !== customer.id)];
      try {
        localStorage.setItem('salampos_cached_customers', JSON.stringify(updated));
      } catch {
        // ignore storage quota errors
      }
      return { cachedCustomers: updated };
    });
  },
  setIsHeldOrdersModalOpen: (open) => set({ isHeldOrdersModalOpen: open }),

  setCustomer: (cust) => {
    set({
      customerId: cust.id ?? null,
      customerName: cust.name,
      customerPhone: cust.phone && cust.phone !== '-' ? cust.phone : '',
      customerTier: cust.type || 'Reguler',
      customerPoints: cust.points || 0,
      recipientId: null,
      recipientName: '',
      recipientPhone: '',
      recipientNotes: '',
      customerRecipients: [],
      redeemedPoints: 0,
      pointsDiscount: 0,
    });
  },

  setRecipient: (recipient) => {
    if (!recipient || get().recipientMode === 'off') {
      set({ recipientId: null, recipientName: '', recipientPhone: '', recipientNotes: '' });
      return;
    }
    set({
      recipientId: recipient.id ?? null,
      recipientName: recipient.name,
      recipientPhone: recipient.phone && recipient.phone !== '-' ? recipient.phone : '',
      recipientNotes: recipient.notes || '',
    });
  },

  setCustomerRecipients: (recipients) => set({ customerRecipients: recipients }),
  clearCustomerRecipients: () => set({ customerRecipients: [] }),

  setOrderNote: (note) => set({ orderNote: note }),

  setRecipientMode: (mode) => {
    const enabled = mode !== 'off';
    try {
      localStorage.setItem('salampos_enable_recipients', String(enabled));
      const existing = loadCrmSettings();
      localStorage.setItem('salampos_crm_settings', JSON.stringify({ ...existing, recipientMode: mode }));
    } catch {
      // ignore storage quota errors
    }
    set((state) => ({
      recipientMode: mode,
      enableRecipients: enabled,
      recipientId: enabled ? state.recipientId : null,
      recipientName: enabled ? state.recipientName : '',
      recipientPhone: enabled ? state.recipientPhone : '',
      recipientNotes: enabled ? state.recipientNotes : '',
    }));
  },

  setEnableRecipients: (enabled) => {
    const currentMode = get().recipientMode;
    const nextMode: RecipientMode = enabled ? (currentMode === 'off' ? 'optional' : currentMode) : 'off';
    get().setRecipientMode(nextMode);
  },

  redeemPoints: (points) => {
    const { customerPoints, getSubtotal, getTotalDiscounts } = get();
    const settings = loadCrmSettings();
    const pointUnitValue = settings.pointValue > 0 ? settings.pointValue : 100;
    const minRedeem = settings.minRedeemPoints >= 0 ? settings.minRedeemPoints : 0;

    const availablePoints = Math.max(0, customerPoints);
    if (points > 0 && availablePoints < minRedeem) {
      return;
    }
    const validPoints = Math.min(availablePoints, Math.max(0, points));
    const pointValue = validPoints * pointUnitValue;
    const maxRedeemable = Math.max(0, getSubtotal() - getTotalDiscounts());
    const finalDiscount = Math.min(pointValue, maxRedeemable);

    set({
      redeemedPoints: validPoints,
      pointsDiscount: finalDiscount,
    });
  },

  holdCurrentOrder: () => {
    const {
      cart,
      customerId,
      customerName,
      recipientId,
      recipientName,
      recipientPhone,
      recipientNotes,
      recipientMode,
      orderNote,
      getGrandTotal,
      heldOrders,
    } = get();
    if (cart.length === 0) return false;

    const keepRecipient = recipientMode !== 'off';
    const newHeld: HeldOrder = {
      id: `HLD-${Date.now().toString().slice(-6)}`,
      createdAt: new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }),
      customerId,
      customerName: customerName || 'Pelanggan Umum',
      recipientId: keepRecipient ? recipientId : null,
      recipientName: keepRecipient && recipientName ? recipientName : undefined,
      recipientPhone: keepRecipient && recipientPhone ? recipientPhone : undefined,
      recipientNotes: keepRecipient && recipientNotes ? recipientNotes : undefined,
      orderNote: orderNote || undefined,
      items: [...cart],
      totalAmount: getGrandTotal(),
    };

    set({
      heldOrders: [newHeld, ...heldOrders],
      cart: [],
      customerId: null,
      customerName: 'Pelanggan Umum',
      customerPoints: 0,
      recipientId: null,
      recipientName: '',
      recipientPhone: '',
      recipientNotes: '',
      customerRecipients: [],
      orderNote: '',
      redeemedPoints: 0,
      pointsDiscount: 0,
      approvalRequestNumber: null,
    });
    return true;
  },

  recallOrder: (orderId) => {
    const { heldOrders, recipientMode } = get();
    const order = heldOrders.find((o) => o.id === orderId);
    if (order) {
      const keepRecipient = recipientMode !== 'off';
      set({
        cart: [...order.items],
        customerId: order.customerId ?? null,
        customerName: order.customerName,
        recipientId: keepRecipient ? order.recipientId ?? null : null,
        recipientName: keepRecipient ? order.recipientName || '' : '',
        recipientPhone: keepRecipient ? order.recipientPhone || '' : '',
        recipientNotes: keepRecipient ? order.recipientNotes || '' : '',
        customerRecipients: [],
        orderNote: order.orderNote || '',
        approvalRequestNumber: null,
        heldOrders: heldOrders.filter((o) => o.id !== orderId),
        isHeldOrdersModalOpen: false,
      });
    }
  },

  removeHeldOrder: (orderId) => {
    const { heldOrders } = get();
    set({ heldOrders: heldOrders.filter((o) => o.id !== orderId) });
  },

  applyOrderDiscount: (discountAmount) => {
    const { cart } = get();
    if (cart.length === 0) return;
    const subtotal = cart.reduce((acc, i) => acc + i.subtotal, 0);
    if (subtotal <= 0) return;

    // Distribute proportionally
    const updated = cart.map((item) => {
      const itemRatio = item.subtotal / subtotal;
      const itemDisc = Math.round(discountAmount * itemRatio);
      return {
        ...item,
        discount_amount: itemDisc,
      };
    });
    set({
      cart: updated,
      ...(discountAmount <= 0 ? { approvalRequestNumber: null } : {}),
    });
  },

  addItem: (product) => {
    const { cart } = get();
    const existingIndex = cart.findIndex((i) => i.product_variant_id === product.product_variant_id);

    // Otomatis assign available multi-satuan options berdasarkan tipe produk
    const defaultUnits: UnitOption[] = [
      { unit_name: 'Pcs', factor: 1, price: product.price },
      { unit_name: 'Dus (12)', factor: 12, price: Math.round(product.price * 12 * 0.95) }, // Grosir Dus 5% off
      { unit_name: 'Karton (24)', factor: 24, price: Math.round(product.price * 24 * 0.90) }, // Grosir Karton 10% off
    ];

    if (existingIndex > -1) {
      const updated = [...cart];
      updated[existingIndex].quantity += 1;
      updated[existingIndex].subtotal = updated[existingIndex].quantity * updated[existingIndex].unit_price;
      set({ cart: updated });
    } else {
      const newItem: CartItem = {
        product_variant_id: product.product_variant_id,
        product_name: product.product_name,
        variant_name: product.variant_name,
        sku: product.sku,
        unit_price: product.price,
        base_price: product.price,
        quantity: 1,
        discount_amount: 0,
        subtotal: product.price,
        unit_name: 'Pcs',
        conversion_factor: 1,
        available_units: defaultUnits,
      };
      set({ cart: [...cart, newItem] });
    }
  },

  updateQuantity: (variantId, delta) => {
    const { cart } = get();
    const updated = cart
      .map((item) => {
        if (item.product_variant_id === variantId) {
          const newQty = item.quantity + delta;
          if (newQty <= 0) return null;
          return {
            ...item,
            quantity: newQty,
            subtotal: newQty * item.unit_price,
          };
        }
        return item;
      })
      .filter(Boolean) as CartItem[];

    set({ cart: updated });
  },

  setItemQuantity: (variantId, quantity) => {
    const { cart } = get();
    const safeQty = Math.max(1, Math.floor(quantity || 1));
    const updated = cart.map((item) =>
      item.product_variant_id === variantId
        ? {
            ...item,
            quantity: safeQty,
            subtotal: safeQty * item.unit_price,
          }
        : item
    );
    set({ cart: updated });
  },

  setItemNote: (variantId, note) => {
    const { cart } = get();
    const updated = cart.map((item) =>
      item.product_variant_id === variantId
        ? { ...item, note: note.trim() ? note : undefined }
        : item
    );
    set({ cart: updated });
  },

  updateItemUnit: (variantId, unitName) => {
    const { cart } = get();
    const updated = cart.map((item) => {
      if (item.product_variant_id === variantId && item.available_units) {
        const found = item.available_units.find((u) => u.unit_name === unitName);
        if (found) {
          return {
            ...item,
            unit_name: found.unit_name,
            conversion_factor: found.factor,
            unit_price: found.price,
            subtotal: item.quantity * found.price,
          };
        }
      }
      return item;
    });

    set({ cart: updated });
  },

  removeItem: (variantId) => {
    const { cart } = get();
    set({ cart: cart.filter((i) => i.product_variant_id !== variantId) });
  },

  clearCart: () =>
    set({
      cart: [],
      customerId: null,
      customerName: 'Pelanggan Umum',
      customerPhone: '',
      customerTier: 'Reguler',
      customerPoints: 0,
      recipientId: null,
      recipientName: '',
      recipientPhone: '',
      recipientNotes: '',
      customerRecipients: [],
      orderNote: '',
      redeemedPoints: 0,
      pointsDiscount: 0,
      approvalRequestNumber: null,
      disableRounding: false,
    }),

  removeCustomer: () =>
    set({
      customerId: null,
      customerName: 'Pelanggan Umum',
      customerPhone: '',
      customerTier: 'Reguler',
      customerPoints: 0,
      recipientId: null,
      recipientName: '',
      recipientPhone: '',
      recipientNotes: '',
      customerRecipients: [],
      redeemedPoints: 0,
      pointsDiscount: 0,
    }),
  setActiveShift: (shift) => set({ activeShift: shift }),
  setSelectedCategory: (cat) => set({ selectedCategory: cat }),
  setCustomerName: (name) => set({ customerName: name }),
  setLastSale: (sale) => set({ lastSale: sale }),
  setIsReceiptModalOpen: (open) => set({ isReceiptModalOpen: open }),
  setIsShiftModalOpen: (open) => set({ isShiftModalOpen: open }),
  setIsPaymentModalOpen: (open) => set({ isPaymentModalOpen: open }),

  getSubtotal: () => {
    return get().cart.reduce((acc, item) => acc + item.subtotal, 0);
  },

  getTierDiscountAmount: () => {
    const { customerName, customerTier, getSubtotal } = get();
    if (customerName === 'Pelanggan Umum') return 0;
    const subtotal = getSubtotal();
    if (subtotal <= 0) return 0;
    const tier = getTierConfig(customerTier);
    if (!tier.discountPercent || tier.discountPercent <= 0) return 0;
    return Math.round(subtotal * (tier.discountPercent / 100));
  },

  getTotalDiscounts: () => {
    const manualAndItemDiscounts = get().cart.reduce((acc, item) => acc + item.discount_amount, 0);
    return manualAndItemDiscounts + get().getTierDiscountAmount();
  },

  getTaxAmount: () => {
    const net = Math.max(0, get().getSubtotal() - get().getTotalDiscounts() - get().pointsDiscount);
    const { taxEnabled, taxRate, taxInclusive } = getEffectiveTaxConfig();
    if (!taxEnabled || taxRate <= 0 || net <= 0) return 0;
    if (taxInclusive) {
      return Math.round(net - net / (1 + taxRate / 100));
    }
    return Math.round(net * (taxRate / 100));
  },

  getRoundingAmount: () => {
    if (get().disableRounding) return 0;
    const net = Math.max(0, get().getSubtotal() - get().getTotalDiscounts() - get().pointsDiscount);
    const { taxInclusive, roundingMode, roundingDirection } = getEffectiveTaxConfig();
    const tax = get().getTaxAmount();
    const baseTotal = taxInclusive ? net : net + tax;
    if (!roundingMode || roundingMode <= 0 || baseTotal <= 0) return 0;
    const rounded =
      roundingDirection === 'ceil'
        ? Math.ceil(baseTotal / roundingMode) * roundingMode
        : Math.round(baseTotal / roundingMode) * roundingMode;
    return rounded - baseTotal;
  },

  getGrandTotal: () => {
    const net = Math.max(0, get().getSubtotal() - get().getTotalDiscounts() - get().pointsDiscount);
    const { taxInclusive } = getEffectiveTaxConfig();
    const tax = get().getTaxAmount();
    const rounding = get().getRoundingAmount();
    const baseTotal = taxInclusive ? net : net + tax;
    return Math.max(0, baseTotal + rounding);
  },
}));
