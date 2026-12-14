import { useEffect, useRef, useState, type FormEvent } from "react";
import { useModalDismiss } from "../lib/useModalDismiss";
import { Link, useNavigate, useSearchParams } from "react-router-dom";
import {
  ArrowLeft,
  ArrowRight,
  Banknote,
  Building2,
  Check,
  ChevronRight,
  ClipboardList,
  Copy,
  CreditCard,
  Eye,
  Glasses,
  Minus,
  Package,
  Plus,
  QrCode,
  Search,
  Trash2,
  TriangleAlert,
  UserPlus,
  Wallet,
  X,
} from "lucide-react";
import QRCode from "qrcode";
import type { Customer } from "../data/customers";
import type { PaymentMethod } from "../data/mock";
import { useCart } from "../context/CartContext";
import { useAuth } from "../store/auth";
import {
  ApiError,
  kasirApi,
  type ApiCustomer,
  type ApiProduct,
  type ApiRecipe,
  type MidtransChannel,
} from "../lib/api";
import { mapApiPo, type KasirPo } from "../lib/po";
import { Avatar, formatIDR } from "../components/ui";
import "../styles/pages.css";

const METHODS: Array<{ id: PaymentMethod; label: string; desc: string; icon: typeof Banknote }> = [
  { id: "Tunai", label: "Tunai", desc: "Pembayaran dengan uang tunai", icon: Banknote },
  { id: "Transfer Bank", label: "Transfer Bank", desc: "Pembayaran melalui transfer bank", icon: Building2 },
  { id: "Kartu Debit/Kredit", label: "Kartu Debit/Kredit", desc: "Visa, Mastercard, JCB, dll", icon: CreditCard },
  { id: "QRIS", label: "QRIS", desc: "Pembayaran dengan QRIS", icon: QrCode },
  { id: "E-Wallet", label: "E-Wallet", desc: "OVO, GoPay, DANA, ShopeePay", icon: Wallet },
];

/** Bank yang nomor VA-nya bisa langsung ditampilkan di kasir. */
const BANKS = [
  { id: "bca", label: "BCA" },
  { id: "bni", label: "BNI" },
  { id: "bri", label: "BRI" },
  { id: "permata", label: "Permata" },
];

function formatExpiry(value?: string): string {
  if (!value) return "";
  const date = new Date(value.replace(" ", "T"));
  if (Number.isNaN(date.getTime())) return "";
  return date.toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit" });
}

type SnapHandler = (token: string, options: { embedId: string }) => void;

type SnapWindow = Window & {
  snap?: {
    embed?: SnapHandler;
    pay?: SnapHandler;
    hide?: () => void;
    show?: () => void;
  };
};

let snapLoader: Promise<void> | null = null;

/** snap.js dimuat sekali per halaman, memakai Client Key publik dari server. */
function loadSnap(snapUrl: string, clientKey: string): Promise<void> {
  if ((window as SnapWindow).snap) return Promise.resolve();
  if (snapLoader) return snapLoader;

  snapLoader = new Promise<void>((resolve, reject) => {
    const script = document.createElement("script");
    script.src = snapUrl;
    script.dataset.clientKey = clientKey;
    script.async = true;
    script.onload = () => resolve();
    script.onerror = () => {
      snapLoader = null;
      reject(new Error("Gagal memuat panel pembayaran Midtrans."));
    };
    document.body.appendChild(script);
  });

  return snapLoader;
}

const FLOW_STEPS = ["Pilih Produk", "Pilih Pelanggan", "Konfirmasi", "Pembayaran", "Selesai"] as const;

type FlowStep = "customer" | "confirm" | "payment";

function CheckoutSteps({ current }: { current: 2 | 3 | 4 | 5 }) {
  return (
    <div className="co-stepper" aria-label="Langkah transaksi">
      {FLOW_STEPS.map((label, index) => {
        const number = index + 1;
        return (
          <div
            key={label}
            className={`co-step ${number < current ? "done" : ""} ${number === current ? "active" : ""}`}
          >
            <span className="co-step-dot">{number}</span>
            <span className="co-step-label">{label}</span>
          </div>
        );
      })}
    </div>
  );
}

function ProductIcon({ category }: { category: string }) {
  if (category === "Aksesoris") return <Package size={20} strokeWidth={1.7} />;
  if (category === "Lensa") return <Eye size={20} strokeWidth={1.7} />;
  return <Glasses size={20} strokeWidth={1.7} />;
}

// Panel "Produk Dipilih" memakai urutan yang sama dengan katalog kasir.
function urutkanProdukDipilih<T extends { category: string; name: string }>(items: T[]): T[] {
  const urutanKategori: Record<string, number> = { Frame: 0, Lensa: 1, Aksesoris: 2 };
  return [...items].sort((a, b) => {
    const selisih = (urutanKategori[a.category] ?? 9) - (urutanKategori[b.category] ?? 9);
    return selisih !== 0 ? selisih : a.name.localeCompare(b.name, "id");
  });
}

export default function CheckoutPage() {
  const cart = useCart();
  const { session } = useAuth();
  const navigate = useNavigate();
  const [params, setParams] = useSearchParams();
  const [query, setQuery] = useState("");
  const [warning, setWarning] = useState<string | null>(null);
  const [cashMode, setCashMode] = useState<"exact" | "manual">(() => {
    const gross = cart.poId ? cart.subtotal : cart.subtotal - cart.discount;
    return cart.cashInput.trim() !== "" && cart.cashPaid !== gross ? "manual" : "exact";
  });
  const [addOpen, setAddOpen] = useState(false);

  useModalDismiss(addOpen, () => setAddOpen(false));
  const [addForm, setAddForm] = useState({ name: "", phone: "", email: "" });
  const [addError, setAddError] = useState("");
  const [customers, setCustomers] = useState<Customer[]>([]);
  const [products, setProducts] = useState<ApiProduct[]>([]);
  const [recipe, setRecipe] = useState<ApiRecipe | null>(null);
  const [po, setPo] = useState<KasirPo | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const [gatewayOrder, setGatewayOrder] = useState<string | null>(
    () => params.get("order") ?? params.get("order_id"),
  );
  const [gateway, setGateway] = useState<{
    status: "pending" | "lunas" | "gagal";
    midtrans: string;
    transactionId?: number;
  } | null>(null);
  const [gatewayError, setGatewayError] = useState<string | null>(null);
  const [channel, setChannel] = useState<MidtransChannel | null>(null);
  const [qrImage, setQrImage] = useState<string | null>(null);
  const [copiedVa, setCopiedVa] = useState(false);
  // Jalur cadangan: akun Midtrans yang belum mengizinkan Core API dibayar
  // lewat panel Snap yang ditanam di halaman ini.
  const [snapToken, setSnapToken] = useState<string | null>(null);
  const [snapRedirectUrl, setSnapRedirectUrl] = useState<string | null>(null);
  const [snapError, setSnapError] = useState<string | null>(null);
  const embeddedToken = useRef<string | null>(null);
  // Dibuat sekali saat halaman dibuka, dipakai ulang bila klik tombol diulang.
  const idempotencyKey = useRef<string>(
    globalThis.crypto?.randomUUID?.() ?? `chk-${Date.now()}-${Math.random().toString(36).slice(2)}`,
  );

  const taxableSubtotal = cart.poId ? cart.subtotal : cart.subtotal - cart.discount;
  const grandTotal = taxableSubtotal;
  const cashShortfall = Math.max(0, grandTotal - cart.cashPaid);
  const cashChange = Math.max(0, cart.cashPaid - grandTotal);

  const rawStep = params.get("step");
  const step: FlowStep = cart.poId
    ? rawStep === "payment" ? "payment" : "confirm"
    : rawStep === "confirm" ? "confirm" : rawStep === "payment" ? "payment" : "customer";
  const current = step === "customer" ? 2 : step === "confirm" ? 3 : 4;

  useEffect(() => {
    let active = true;
    Promise.all([kasirApi.customers(), kasirApi.catalog()])
      .then(([customerRows, catalogRows]) => {
        if (!active) return;
        setCustomers(customerRows.map((row: ApiCustomer): Customer => ({
          id: String(row.id_pelanggan),
          code: `PLG-${String(row.id_pelanggan).padStart(4, "0")}`,
          name: row.nama_pelanggan,
          initials: row.nama_pelanggan.split(/\s+/).slice(0, 2).map((part) => part[0] ?? "").join("").toUpperCase(),
          phone: row.no_hp ?? "-",
          email: "",
          hasResep: Number(row.jml_resep ?? 0) > 0,
          poActive: Number(row.po_aktif ?? 0),
          branch: session?.branch ?? "Cabang",
        })));
        setProducts(catalogRows);
      })
      .catch((error: unknown) => {
        if (active) setWarning(error instanceof Error ? error.message : "Data checkout gagal dimuat dari server.");
      });
    return () => {
      active = false;
    };
  }, [session?.branch]);

  useEffect(() => {
    const customerId = Number(cart.customer?.id);
    if (!customerId) {
      setRecipe(null);
      return;
    }

    let active = true;
    kasirApi.recipes(customerId, "aktif")
      .then((rows) => {
        if (active) setRecipe(rows[0] ?? null);
      })
      .catch((error: unknown) => {
        if (active) setWarning(error instanceof Error ? error.message : "Resep pelanggan gagal dimuat.");
      });
    return () => {
      active = false;
    };
  }, [cart.customer?.id]);

  useEffect(() => {
    if (!cart.poId) {
      setPo(null);
      return;
    }
    let active = true;
    kasirApi.order(Number(cart.poId))
      .then((result) => {
        if (active) setPo(mapApiPo(result.order, result.items, result.timeline));
      })
      .catch((error: unknown) => {
        if (active) setWarning(error instanceof Error ? error.message : "Data PO gagal dimuat.");
      });
    return () => {
      active = false;
    };
  }, [cart.poId]);

  // Uang pas selalu mengikuti total terbaru (misalnya setelah diskon diubah).
  useEffect(() => {
    if (cart.method === "Tunai" && cashMode === "exact") {
      cart.setCashInput(String(grandTotal));
    }
  }, [cart.method, grandTotal, cashMode]);

  useEffect(() => {
    window.scrollTo({ top: 0, behavior: "smooth" });
  }, [step]);

  // Jangan biarkan langkah lanjutan terbuka tanpa produk/pelanggan.
  useEffect(() => {
    if (cart.receipt) return;
    // Halaman status pembayaran gateway tetap boleh dibuka tanpa keranjang.
    if (gatewayOrder) return;
    if (cart.items.length === 0) {
      navigate("/transaksi-baru", { replace: true });
      return;
    }
    if (step !== "customer" && !cart.customer) {
      setParams({}, { replace: true });
    }
  }, [cart.receipt, cart.items.length, cart.customer, step, navigate, setParams, gatewayOrder]);

  const customer = cart.customer;

  const results = customers.filter((c) =>
    `${c.name} ${c.phone} ${c.code}`.toLowerCase().includes(query.toLowerCase()),
  );

  // Resep aktif dari API, fallback ke snapshot resep PO agar pengambilan PO tetap menampilkan resep.
  const resep = recipe ? {
    od: { sph: recipe.od_sph ?? "-", cyl: recipe.od_cyl ?? "", axis: recipe.od_axis ?? "" },
    os: { sph: recipe.os_sph ?? "-", cyl: recipe.os_cyl ?? "", axis: recipe.os_axis ?? "" },
    pd: recipe.pd ?? "-",
    add: recipe.add_power ?? "-",
  } : po?.resepSnapshot ?? null;

  const go = (next: FlowStep) => {
    setWarning(null);
    setParams(next === "customer" ? {} : { step: next });
  };

  const pick = (c: Customer) => {
    cart.setCustomer(c);
    setQuery("");
    setWarning(null);
    go("confirm");
  };

  const openAddCustomer = () => {
    setAddForm({ name: "", phone: "", email: "" });
    setAddError("");
    setAddOpen(true);
  };

  const submitCustomer = async (e: FormEvent) => {
    e.preventDefault();
    if (!addForm.name.trim() || !addForm.phone.trim()) {
      setAddError("Nama dan nomor HP pelanggan wajib diisi.");
      return;
    }
    setAddError("");
    try {
      const row = await kasirApi.createCustomer({
        name: addForm.name.trim(),
        phone: addForm.phone.trim(),
        address: "",
      });
      const created: Customer = {
        id: String(row.id_pelanggan),
        code: `PLG-${String(row.id_pelanggan).padStart(4, "0")}`,
        name: row.nama_pelanggan,
        initials: row.nama_pelanggan.split(/\s+/).slice(0, 2).map((part) => part[0] ?? "").join("").toUpperCase(),
        phone: row.no_hp ?? "-",
        email: addForm.email.trim(),
        hasResep: Number(row.jml_resep ?? 0) > 0,
        poActive: Number(row.po_aktif ?? 0),
        branch: session?.branch ?? "Cabang",
      };
      setCustomers((prev) => [created, ...prev]);
      cart.setCustomer(created);
      setAddOpen(false);
      go("confirm");
    } catch (error) {
      setAddError(error instanceof Error ? error.message : "Pelanggan gagal disimpan.");
    }
  };

  const chooseExactCash = () => {
    setCashMode("exact");
    cart.setCashInput(String(grandTotal));
    setWarning(null);
  };

  const chooseManualCash = () => {
    setCashMode("manual");
    cart.setCashInput("");
    setWarning(null);
  };

  const finish = async () => {
    if (isSaving) return;
    if (cart.items.length === 0) {
      setWarning("Keranjang masih kosong. Tambahkan produk terlebih dahulu.");
      return;
    }
    if (!cart.customer) {
      setWarning("Pilih pelanggan terlebih dahulu sebelum menyelesaikan transaksi.");
      return;
    }
    if (cart.method === "Tunai") {
      if (cart.cashInput.trim() === "") {
        setWarning("Pilih Uang Pas atau masukkan jumlah uang tunai yang dibayar.");
        return;
      }
      if (cart.cashPaid < grandTotal) {
        setWarning(`Jumlah dibayar kurang ${formatIDR(grandTotal - cart.cashPaid)} dari total pembayaran.`);
        return;
      }
    }
    const customerId = Number(cart.customer.id);
    if (!Number.isSafeInteger(customerId) || customerId <= 0) {
      setWarning("Pelanggan tidak valid. Pilih pelanggan yang tersimpan di database.");
      return;
    }
    // Verifikasi stok dari katalog API sebelum menyimpan transaksi.
    const kurang = cart.poId ? [] : cart.items
      .map((i) => ({ item: i, saldo: products.find((product) => String(product.id) === i.id)?.stok }))
      .filter((x) => x.saldo !== undefined && x.item.qty > (x.saldo as number));
    if (kurang.length > 0) {
      const names = kurang.map((x) => `${x.item.name} (tersedia ${x.saldo})`).join(", ");
      setWarning(`Stok tidak mencukupi: ${names}. Kurangi jumlah atau ajukan PO untuk barang tersebut.`);
      return;
    }

    setIsSaving(true);
    setWarning(null);
    try {
      if (cart.poId) {
        const completed = await kasirApi.completeOrder(
          Number(cart.poId),
          cart.method,
          cart.method === "Tunai" ? cart.cashPaid : undefined,
        );
        const saved = await kasirApi.transaction(completed.transaction.id_transaksi);
        const transaction = saved.transaction;
        const dateTime = new Date(transaction.tanggal_transaksi.replace(" ", "T"));
        cart.complete({
          no: transaction.kode_transaksi,
          date: dateTime.toLocaleDateString("id-ID", { day: "2-digit", month: "short", year: "numeric" }),
          time: dateTime.toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit" }).replace(".", ":"),
          items: saved.items.map((item) => ({
            id: String(item.barang_id),
            name: item.nama_barang,
            brand: item.merek ?? "-",
            category: item.jenis,
            price: Number(item.harga),
            qty: Number(item.jumlah),
          })),
          subtotal: saved.items.reduce((sum, item) => sum + Number(item.subtotal), 0),
          discount: Number(transaction.diskon),
          discountPercent: 0,
          total: Number(transaction.total),
          tax: Number(transaction.pajak),
          paid: Number(saved.payment[0]?.jumlah_bayar ?? transaction.jumlah_bayar ?? transaction.total),
          change: Math.max(0, Number(saved.payment[0]?.jumlah_bayar ?? transaction.jumlah_bayar ?? transaction.total) - Number(transaction.total)),
          customer: cart.customer,
          method: String(saved.payment[0]?.metode_pembayaran ?? transaction.metode_pembayaran ?? cart.method) as PaymentMethod,
          poId: cart.poId,
        });
        navigate(`/transaksi-berhasil?id=${transaction.id_transaksi}`);
        return;
      }

      await kasirApi.clearCart();
      for (const item of cart.items) {
        await kasirApi.setCartItem(Number(item.id), item.qty);
      }

      const saved = await kasirApi.checkout({
        customerId,
        paymentMethod: cart.method,
        ...(cart.method === "Tunai" ? { amountPaid: cart.cashPaid } : {}),
        discountAmount: cart.discount,
        idempotencyKey: idempotencyKey.current,
      });
      const transaction = saved.transaction;
      const dateTime = new Date(transaction.tanggal_transaksi.replace(" ", "T"));
      const persistedReceipt = {
        no: transaction.kode_transaksi,
        date: dateTime.toLocaleDateString("id-ID", { day: "2-digit", month: "short", year: "numeric" }),
        time: dateTime.toLocaleTimeString("id-ID", { hour: "2-digit", minute: "2-digit" }).replace(".", ":"),
        items: saved.items.map((item) => ({
          id: String(item.barang_id),
          name: item.nama_barang,
          brand: item.merek ?? "-",
          category: item.jenis,
          price: Number(item.harga),
          qty: Number(item.jumlah),
        })),
        subtotal: saved.items.reduce((sum, item) => sum + Number(item.subtotal), 0),
        discount: Number(transaction.diskon),
        discountPercent: cart.discountPercent,
        total: Number(transaction.total),
        tax: Number(transaction.pajak),
        paid: Number(transaction.jumlah_bayar ?? transaction.total),
        change: Math.max(0, Number(transaction.jumlah_bayar ?? transaction.total) - Number(transaction.total)),
        customer: cart.customer,
        method: cart.method,
        poId: cart.poId,
      };
      cart.complete(persistedReceipt);
      navigate(`/transaksi-berhasil?id=${transaction.id_transaksi}`);
    } catch (error) {
      if (error instanceof ApiError) setWarning(error.message);
      else setWarning(error instanceof Error ? error.message : "Transaksi gagal disimpan.");
    } finally {
      setIsSaving(false);
    }
  };

  // Polling status: hosting gratis menolak webhook, jadi kasir menanyakan langsung.
  useEffect(() => {
    if (!gatewayOrder) return;
    let active = true;
    let timer: number | undefined;

    const check = async () => {
      try {
        const res = await kasirApi.midtransStatus(gatewayOrder);
        if (!active) return;
        setGateway({ status: res.status, midtrans: res.midtrans, transactionId: res.transaction?.id_transaksi });
        if (res.channel) setChannel(res.channel);
        if (res.redirectUrl) setSnapRedirectUrl(res.redirectUrl);
        setGatewayError(null);

        if (res.status === "pending") {
          timer = window.setTimeout(check, 5000);
        } else {
          await kasirApi.clearCart().catch(() => undefined);
        }
      } catch (error) {
        if (!active) return;
        setGatewayError(error instanceof Error ? error.message : "Gagal memeriksa status pembayaran.");
        timer = window.setTimeout(check, 8000);
      }
    };

    check();

    return () => {
      active = false;
      if (timer) window.clearTimeout(timer);
    };
  }, [gatewayOrder]);

  // QR ditampilkan langsung di kasir; tidak perlu halaman Snap.
  useEffect(() => {
    if (channel?.type !== "qris") {
      setQrImage(null);
      return;
    }

    let active = true;
    QRCode.toDataURL(channel.qrString, { margin: 1, width: 280 })
      .then((url) => {
        if (active) setQrImage(url);
      })
      .catch(() => {
        if (active) setQrImage(null);
      });

    return () => {
      active = false;
    };
  }, [channel]);

  // Jalur cadangan: panel Snap ditanam di halaman ini saat akun belum boleh Core API.
  useEffect(() => {
    if (!gatewayOrder || !snapToken || channel) return;
    if (gateway?.status === "lunas" || gateway?.status === "gagal") return;
    if (embeddedToken.current === snapToken) return;

    let active = true;
    (async () => {
      try {
        const config = await kasirApi.midtransConfig();
        await loadSnap(config.snapJsUrl, config.clientKey);
        if (!active) return;
        const snap = (window as SnapWindow).snap;
        if (snap?.embed) {
          embeddedToken.current = snapToken;
          snap.embed(snapToken, { embedId: "snap-embed" });
        } else if (snap?.pay) {
          embeddedToken.current = snapToken;
          snap.pay(snapToken, { embedId: "snap-embed" });
        } else {
          throw new Error("Panel pembayaran Midtrans tidak tersedia.");
        }
        setSnapError(null);
      } catch (error) {
        if (active) {
          setSnapError(error instanceof Error ? error.message : "Panel pembayaran gagal dimuat.");
        }
      }
    })();

    return () => {
      active = false;
    };
  }, [gatewayOrder, snapToken, channel, gateway?.status]);

  const resetGateway = () => {
    idempotencyKey.current =
      globalThis.crypto?.randomUUID?.() ?? `chk-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    // snap.js menolak embed kedua kalau sesi sebelumnya belum ditutup.
    try {
      (window as SnapWindow).snap?.hide?.();
    } catch {
      /* abaikan: panel mungkin belum pernah dibuka */
    }
    const mount = document.getElementById("snap-embed");
    if (mount) mount.innerHTML = "";
    embeddedToken.current = null;
    setGatewayOrder(null);
    setGateway(null);
    setChannel(null);
    setSnapToken(null);
    setSnapRedirectUrl(null);
    setSnapError(null);
    setGatewayError(null);
    setCopiedVa(false);
  };

  const payWithMidtrans = async (overrides?: { method?: PaymentMethod; bank?: string }) => {
    const customerId = Number(cart.customer?.id);
    if (!Number.isSafeInteger(customerId) || customerId <= 0) {
      setWarning("Pilih pelanggan terlebih dahulu.");
      return;
    }

    setWarning(null);
    setGatewayError(null);
    setIsSaving(true);

    try {
      await kasirApi.clearCart();
      for (const item of cart.items) {
        await kasirApi.setCartItem(Number(item.id), item.qty);
      }

      const res = await kasirApi.createMidtransPayment({
        customerId,
        paymentMethod: overrides?.method ?? cart.method,
        ...(overrides?.bank ? { bank: overrides.bank } : {}),
        discountAmount: cart.discount,
        idempotencyKey: idempotencyKey.current,
      });

      setSnapRedirectUrl(res.redirectUrl ?? null);

      // QRIS/VA asli dari Core API ditampilkan langsung oleh aplikasi.
      if (res.channel) {
        setChannel(res.channel);
        setGatewayOrder(res.orderId);
        setIsSaving(false);
        return;
      }

      // Akun yang belum diizinkan Core API: panel Snap ditanam di halaman ini.
      if (res.snapToken) {
        setSnapToken(res.snapToken);
        setGatewayOrder(res.orderId);
        setIsSaving(false);
        return;
      }

      if (!res.redirectUrl) {
        throw new Error("Midtrans tidak mengembalikan cara pembayaran.");
      }

      setGatewayOrder(res.orderId);
      window.location.assign(res.redirectUrl);
    } catch (error) {
      setWarning(
        error instanceof ApiError
          ? error.message
          : error instanceof Error
            ? error.message
            : "Gagal membuat tagihan pembayaran.",
      );
      setIsSaving(false);
    }
  };

  const copyVaNumber = async (value: string) => {
    try {
      await navigator.clipboard.writeText(value);
      setCopiedVa(true);
      window.setTimeout(() => setCopiedVa(false), 2000);
    } catch {
      setCopiedVa(false);
    }
  };

  if (gatewayOrder) {
    const status = gateway?.status ?? "pending";
    const labelMidtrans: Record<string, string> = {
      not_created: "Menunggu metode dipilih",
      pending: "Menunggu pembayaran",
      settlement: "Pembayaran diterima",
      capture: "Pembayaran diterima",
      expire: "Tagihan kedaluwarsa",
      cancel: "Dibatalkan",
      deny: "Ditolak",
      failure: "Gagal",
    };

    return (
      <div className="page co-flow">
        <CheckoutSteps current={status === "lunas" ? 5 : 4} />

        <section className="co-card co-pay-card">
          <div className="section-head">
            <div>
              <h2>Status Pembayaran</h2>
              <div className="section-desc">Tagihan {gatewayOrder}</div>
            </div>
          </div>

          <div className={`notice ${status === "lunas" ? "notice-ok" : ""}`} role="status">
            {status === "lunas" ? (
              <ClipboardList size={16} />
            ) : status === "gagal" ? (
              <TriangleAlert size={16} />
            ) : (
              <QrCode size={16} />
            )}
            <span>
              {status === "lunas"
                ? "Pembayaran berhasil. Transaksi tercatat lunas dan stok sudah dipotong."
                : status === "gagal"
                  ? "Pembayaran tidak berhasil. Tagihan ditutup dan stok tidak berubah."
                  : channel?.type === "qris"
                    ? "Pindai kode QRIS di bawah dengan aplikasi e-wallet atau m-banking. Status diperbarui otomatis."
                    : channel?.type === "va"
                      ? "Transfer ke nomor virtual account di bawah. Status diperbarui otomatis."
                      : snapToken
                        ? "Selesaikan pembayaran pada panel Midtrans di bawah. Status diperbarui otomatis."
                        : "Menunggu pembayaran. Selesaikan di halaman Midtrans; status diperbarui otomatis."}
            </span>
          </div>

          <div className="co-pay-totals">
            <div className="sum-row">
              <span>Status Midtrans</span>
              <b>{labelMidtrans[gateway?.midtrans ?? "pending"] ?? gateway?.midtrans}</b>
            </div>
            {channel?.expiry && status === "pending" ? (
              <div className="sum-row">
                <span>Berlaku sampai</span>
                <b>{formatExpiry(channel.expiry)}</b>
              </div>
            ) : null}
          </div>

          {channel?.type === "qris" && status === "pending" ? (
            <div className="co-channel">
              {qrImage ? (
                <img className="co-qr" src={qrImage} alt="Kode QRIS pembayaran" width={280} height={280} />
              ) : (
                <div className="co-qr-loading">Menyiapkan kode QRIS...</div>
              )}
              <div className="co-channel-note">Nominal {formatIDR(grandTotal)}</div>
            </div>
          ) : null}

          {channel?.type === "va" && status === "pending" ? (
            <div className="co-channel">
              <div className="co-va-bank">Virtual Account {channel.bank}</div>
              <div className="co-va-number">
                <b>{channel.vaNumber}</b>
                <button
                  type="button"
                  className="btn btn-ghost btn-sm"
                  onClick={() => copyVaNumber(channel.vaNumber)}
                >
                  {copiedVa ? <Check size={14} /> : <Copy size={14} />}
                  {copiedVa ? "Tersalin" : "Salin"}
                </button>
              </div>
              <div className="co-channel-note">
                Nominal {formatIDR(grandTotal)} · transfer tepat sampai digit terakhir.
              </div>
            </div>
          ) : null}

          {snapToken && !channel && status === "pending" ? (
            <div className="co-snap">
              <div id="snap-embed" className="co-snap-embed" />
              {snapError ? (
                <div className="notice">
                  <TriangleAlert size={16} />
                  {snapError}
                </div>
              ) : null}
              {snapRedirectUrl ? (
                <a className="link-action" href={snapRedirectUrl} target="_blank" rel="noreferrer">
                  Buka halaman pembayaran di tab baru
                </a>
              ) : null}
            </div>
          ) : null}

          {!snapToken && !channel && snapRedirectUrl && status === "pending" ? (
            <div className="co-snap">
              <a className="link-action" href={snapRedirectUrl} target="_blank" rel="noreferrer">
                Buka halaman pembayaran Midtrans
              </a>
            </div>
          ) : null}

          {gatewayError ? (
            <div className="notice">
              <TriangleAlert size={16} />
              {gatewayError}
            </div>
          ) : null}

          <div className="co-flow-actions">
            <button type="button" className="btn btn-ghost" onClick={resetGateway}>
              <ArrowLeft size={16} />
              Kembali
            </button>
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => {
                if (status === "lunas" && gateway?.transactionId) {
                  navigate(`/transaksi-berhasil?id=${gateway.transactionId}`);
                  return;
                }
                resetGateway();
              }}
            >
              {status === "lunas" ? "Lihat Struk" : status === "gagal" ? "Transaksi Baru" : "Tutup"}
              <ArrowRight size={16} />
            </button>
          </div>
        </section>
      </div>
    );
  }

  const poNotice = po ? (
    <div className="notice notice-ok" role="status">
      <ClipboardList size={16} />
      Transaksi ini menyelesaikan pengambilan <b>{po?.number ?? `PO #${cart.poId}`}</b>
      {po?.customer ? ` untuk ${po.customer}.` : "."}
      <button
        type="button"
        className="link-action"
        style={{ marginLeft: "auto" }}
        onClick={() => cart.setPoId(null)}
      >
        Lepas tautan PO
      </button>
    </div>
  ) : null;

  if (step === "customer") {
    return (
      <div className="page co-flow">
        <CheckoutSteps current={2} />

        <section className="co-card co-pick-card">
          <div className="section-head">
            <div>
              <h2>Pilih Pelanggan</h2>
            </div>
            <button type="button" className="btn btn-ghost btn-sm" onClick={openAddCustomer}>
              <UserPlus size={15} />
              Tambah Pelanggan
            </button>
          </div>

          <label className="toolbar-search co-search" aria-label="Cari pelanggan">
            <Search size={16} />
            <input
              type="search"
              placeholder="Cari nama, nomor HP, atau kode pelanggan."
              value={query}
              onChange={(e) => setQuery(e.target.value)}
            />
          </label>

          <div className="cust-pick co-cust-pick">
            {results.map((c) => (
              <button key={c.id} type="button" className="cust-pick-row" onClick={() => pick(c)}>
                <Avatar initials={c.initials} size={40} />
                <span className="pick-body">
                  <b>{c.name}</b>
                  <span>
                    {c.code} · {c.phone}
                  </span>
                </span>
                <ChevronRight size={18} className="co-row-chevron" />
              </button>
            ))}
            {results.length === 0 ? <div className="empty-note">Pelanggan tidak ditemukan.</div> : null}
          </div>

          <button
            type="button"
            className="btn btn-ghost full"
            onClick={() => navigate("/transaksi-baru")}
          >
            <ArrowLeft size={16} />
            Kembali ke Pilih Produk
          </button>
        </section>

        {addOpen ? (
          <div className="overlay po-modal-overlay" onClick={() => setAddOpen(false)}>
            <div className="drawer simple-modal" onClick={(e) => e.stopPropagation()} role="dialog" aria-modal="true">
              <div className="simple-modal-head">
                <div className="smh-left">
                  <div className="smh-ico">
                    <UserPlus size={20} />
                  </div>
                  <div>
                    <h2>Tambah Pelanggan</h2>
                    <p>Lengkapi nama dan nomor kontak pelanggan baru.</p>
                  </div>
                </div>
                <button className="icon-pill" aria-label="Tutup" onClick={() => setAddOpen(false)}>
                  <X size={18} />
                </button>
              </div>

              <form onSubmit={submitCustomer} className="drawer-form simple-modal-form" noValidate>
                {addError ? (
                  <div className="form-error" role="alert">
                    {addError}
                  </div>
                ) : null}

                <label className="afield">
                  <span>Nama Pelanggan *</span>
                  <input
                    value={addForm.name}
                    onChange={(e) => setAddForm({ ...addForm, name: e.target.value })}
                    placeholder="cth. Siti Rahma"
                  />
                </label>

                <div className="simple-two-col">
                  <label className="afield">
                    <span>Nomor HP / WhatsApp *</span>
                    <input
                      inputMode="tel"
                      value={addForm.phone}
                      onChange={(e) => setAddForm({ ...addForm, phone: e.target.value })}
                      placeholder="cth. 0812 3456 7890"
                    />
                  </label>

                  <label className="afield">
                    <span>Email (opsional)</span>
                    <input
                      value={addForm.email}
                      onChange={(e) => setAddForm({ ...addForm, email: e.target.value })}
                      placeholder="nama@email.com"
                    />
                  </label>
                </div>

                <div className="drawer-foot">
                  <button type="button" className="btn btn-ghost" onClick={() => setAddOpen(false)}>
                    Batal
                  </button>
                  <button type="submit" className="btn btn-primary">
                    <UserPlus size={16} />
                    Simpan Pelanggan
                  </button>
                </div>
              </form>
            </div>
          </div>
        ) : null}
      </div>
    );
  }

  if (!customer) return null;

  if (step === "confirm") {
    return (
      <div className="page co-flow">
        <CheckoutSteps current={3} />
        {poNotice}

        <section className="co-card">
          <div className="section-head">
            <h2>Data Pelanggan</h2>
            {!cart.poId ? (
              <button type="button" className="btn btn-ghost btn-sm" onClick={() => go("customer")}>Ubah</button>
            ) : null}
          </div>
          <div className="cust-card">
            <Avatar initials={customer.initials} size={46} />
            <div className="cc-body">
              <b>{customer.name}</b>
              <div className="cc-meta">
                <span>{customer.code}</span>
                <span>{customer.phone}</span>
                {customer.email ? <span>{customer.email}</span> : null}
              </div>
            </div>
          </div>
        </section>

        <section className="co-card">
          <div className="section-head">
            <h2>Resep Mata</h2>
            <button type="button" className="btn btn-ghost btn-sm" onClick={() => navigate("/resep-mata")}>
              <Glasses size={15} />
              Lihat Arsip Resep
            </button>
          </div>
          {resep ? (
            <table className="rx-table">
              <thead>
                <tr>
                  <th>Mata</th>
                  <th>SPH</th>
                  <th>CYL</th>
                  <th>AXIS</th>
                  <th>ADD</th>
                  <th>PD</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td>OD (Kanan)</td>
                  <td>{resep.od.sph}</td>
                  <td>{resep.od.cyl || "0.00"}</td>
                  <td>{resep.od.axis || "-"}</td>
                  <td>{resep.add ?? "-"}</td>
                  <td>{resep.pd}</td>
                </tr>
                <tr>
                  <td>OS (Kiri)</td>
                  <td>{resep.os.sph}</td>
                  <td>{resep.os.cyl || "0.00"}</td>
                  <td>{resep.os.axis || "-"}</td>
                  <td>{resep.add ?? "-"}</td>
                  <td>{resep.pd}</td>
                </tr>
              </tbody>
            </table>
          ) : (
            <div className="empty-note">Belum ada resep tersimpan untuk pelanggan ini.</div>
          )}
        </section>

        <section className="co-card">
          <div className="section-head">
            <h2>Produk Dipilih</h2>
            {!cart.poId ? (
              <button type="button" className="btn btn-ghost btn-sm" onClick={() => navigate("/transaksi-baru")}>
                <Plus size={15} />
                Tambah Produk
              </button>
            ) : null}
          </div>

          {cart.items.length === 0 ? (
            <div className="empty-note">Belum ada produk dipilih.</div>
          ) : (
            urutkanProdukDipilih(cart.items).map((i) => {
              const saldo = products.find((product) => String(product.id) === i.id)?.stok;
              const kurangStok = saldo !== undefined && i.qty > saldo;
              return (
                <div key={i.id}>
                  <div className="co-product-line">
                    <span className="cl-ico">
                      <ProductIcon category={i.category} />
                    </span>
                    <span className="cl-body">
                      <b>{i.name}</b>
                      <span>
                        {i.brand} · {i.category}
                        {saldo !== undefined ? ` · Stok cabang: ${saldo} unit` : ""}
                      </span>
                    </span>
                    <span className="qty-box">
                      {!cart.poId ? <button onClick={() => cart.setQty(i.id, i.qty - 1)} aria-label="Kurangi"><Minus size={14} /></button> : null}
                      <b>{i.qty}</b>
                      {!cart.poId ? <button onClick={() => cart.setQty(i.id, i.qty + 1)} aria-label="Tambah"><Plus size={14} /></button> : null}
                    </span>
                    <span className="ci-price">{formatIDR(i.price * i.qty)}</span>
                    {!cart.poId ? (
                      <button className="ci-remove" onClick={() => cart.remove(i.id)} aria-label={`Hapus ${i.name}`}>
                        <Trash2 size={16} />
                      </button>
                    ) : null}
                  </div>
                  {!cart.poId && kurangStok ? (
                    <div className="co-stock-warn">
                      <span>Stok cabang hanya tersedia {saldo} unit (diminta {i.qty} unit).</span>
                      <Link className="btn btn-ghost btn-sm" to={`/pemesanan?productId=${i.id}`}>
                        <ClipboardList size={14} />
                        Buat PO
                      </Link>
                    </div>
                  ) : null}
                </div>
              );
            })
          )}
        </section>

        <div className="co-flow-actions">
          {!cart.poId ? (
            <button type="button" className="btn btn-ghost" onClick={() => go("customer")}>
              <ArrowLeft size={16} />
              Ubah Pelanggan
            </button>
          ) : null}
          <button type="button" className="btn btn-primary" onClick={() => go("payment")}>
            Lanjut ke Ringkasan
            <ArrowRight size={16} />
          </button>
        </div>
      </div>
    );
  }

  return (
    <div className="page co-flow">
      <CheckoutSteps current={4} />
      {poNotice}

      <section className="co-card co-pay-card">
        <div className="section-head">
          <div>
            <h2>Ringkasan Pesanan</h2>
            <div className="section-desc">
              {customer.name} · {customer.code}
            </div>
          </div>
          {!cart.poId ? (
            <button type="button" className="btn btn-ghost btn-sm" onClick={() => go("confirm")}>Ubah Pesanan</button>
          ) : null}
        </div>

        <div>
          {urutkanProdukDipilih(cart.items).map((i) => (
            <div key={i.id} className="co-product-line">
              <span className="cl-ico">
                <ProductIcon category={i.category} />
              </span>
              <span className="cl-body">
                <b>{i.name}</b>
                <span>
                  {i.brand} · {i.category} · {i.qty} × {formatIDR(i.price)}
                </span>
              </span>
              <span className="ci-price">{formatIDR(i.price * i.qty)}</span>
            </div>
          ))}
        </div>

        <div className="co-pay-totals">
          <div className="sum-row">
            <span>Subtotal</span>
            <b>{formatIDR(cart.subtotal)}</b>
          </div>
          <div className="sum-row">
            <span>% Diskon</span>
            <span className="sum-inline">
              <input
                className="sum-input"
                value={cart.poId ? "0" : cart.discountInput}
                onChange={(e) => cart.setDiscountPercent(e.target.value)}
                inputMode="decimal"
                aria-label="Diskon dalam persen"
                disabled={Boolean(cart.poId)}
              />
              <b>{formatIDR(cart.poId ? 0 : cart.discount)}</b>
            </span>
          </div>
          <div className="sum-total">
            <span>Total Pembayaran</span>
            <b>{formatIDR(grandTotal)}</b>
          </div>
        </div>

        <div className="mini-label" style={{ letterSpacing: 1.3 }}>
          METODE PEMBAYARAN
        </div>
        <div className="pay-list">
          {METHODS.map((m) => {
            const Icon = m.icon;
            return (
              <button
                key={m.id}
                type="button"
                className={`pay-opt ${cart.method === m.id ? "on" : ""}`}
                onClick={() => {
                  cart.setMethod(m.id);
                  setWarning(null);
                  // QRIS langsung menampilkan kode QR; transfer bank menunggu pilihan bank.
                  if (m.id === "QRIS" && !cart.poId) void payWithMidtrans({ method: "QRIS" });
                }}
                disabled={isSaving}
              >
                <span className="po-ico">
                  <Icon size={18} />
                </span>
                <span className="po-body">
                  <b>{m.label}</b>
                  <span>{m.desc}</span>
                </span>
                <span className="radio-dot" />
              </button>
            );
          })}
        </div>

        {cart.method === "Transfer Bank" && !cart.poId ? (
          <div className="bank-pick">
            <div className="mini-label" style={{ letterSpacing: 1.2 }}>
              PILIH BANK TUJUAN
            </div>
            <div className="bank-chips">
              {BANKS.map((bank) => (
                <button
                  key={bank.id}
                  type="button"
                  className="bank-chip"
                  disabled={isSaving}
                  onClick={() => payWithMidtrans({ method: "Transfer Bank", bank: bank.id })}
                >
                  {bank.label}
                </button>
              ))}
            </div>
            <div className="section-desc">Nomor virtual account muncul setelah bank dipilih.</div>
          </div>
        ) : null}

        {cart.method === "Tunai" ? (
          <div className="cash-box">
            <div className="cash-mode-toggle" role="group" aria-label="Cara pembayaran tunai">
              <button
                type="button"
                className={`cash-mode-btn ${cashMode === "exact" ? "on" : ""}`}
                aria-pressed={cashMode === "exact"}
                onClick={chooseExactCash}
              >
                Uang Pas
              </button>
              <button
                type="button"
                className={`cash-mode-btn ${cashMode === "manual" ? "on" : ""}`}
                aria-pressed={cashMode === "manual"}
                onClick={chooseManualCash}
              >
                Input Manual
              </button>
            </div>

            {cashMode === "exact" ? (
              <div className="cash-exact-display">
                <span>Jumlah Dibayar</span>
                <b>{formatIDR(grandTotal)}</b>
              </div>
            ) : (
              <div className="cash-field">
                <div className="cash-label-row">
                  <label htmlFor="cash-paid-input">Jumlah Dibayar</label>
                </div>
                <div className="cash-input-wrap">
                  <span className="cash-prefix">Rp</span>
                  <input
                    id="cash-paid-input"
                    type="text"
                    inputMode="numeric"
                    placeholder={grandTotal.toLocaleString("id-ID")}
                    value={cart.cashInput}
                    onChange={(e) => {
                      cart.setCashInput(e.target.value);
                      setWarning(null);
                    }}
                  />
                </div>
              </div>
            )}

            <div className={`cash-change-row ${cashShortfall > 0 ? "is-short" : ""}`}>
              <span>{cashShortfall > 0 ? "Kurang Bayar" : "Kembalian"}</span>
              <b>
                {cashShortfall > 0
                  ? `- ${formatIDR(cashShortfall)}`
                  : formatIDR(cashChange)}
              </b>
            </div>
          </div>
        ) : null}

        {warning ? (
          <div className="notice">
            <TriangleAlert size={16} />
            {warning}
          </div>
        ) : null}

        {(cart.method === "Kartu Debit/Kredit" || cart.method === "E-Wallet") && !cart.poId ? (
          <div className="notice" style={{ alignItems: "center", gap: 10 }}>
            <QrCode size={16} />
            <span style={{ flex: 1 }}>
              {cart.method === "E-Wallet"
                ? "E-Wallet dibayar lewat halaman Midtrans (GoPay, ShopeePay, OVO, DANA)."
                : "Kartu debit/kredit diverifikasi lewat halaman Midtrans (3DS)."}
            </span>
            <button
              type="button"
              className="btn btn-primary btn-sm"
              onClick={() => payWithMidtrans()}
              disabled={isSaving}
            >
              Bayar via Midtrans
            </button>
          </div>
        ) : null}

        <div className="co-flow-actions">
          <button type="button" className="btn btn-ghost" onClick={() => go("confirm")}>
            <ArrowLeft size={16} />
            Periksa Kembali
          </button>
          {cart.method === "Tunai" || cart.poId ? (
            <button type="button" className="btn btn-primary" onClick={finish} disabled={isSaving}>
              {isSaving ? "Menyimpan transaksi..." : "Konfirmasi Transaksi"}
              <ArrowRight size={16} />
            </button>
          ) : cart.method === "QRIS" ? (
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => payWithMidtrans({ method: "QRIS" })}
              disabled={isSaving}
            >
              {isSaving ? "Membuat tagihan..." : "Tampilkan QRIS"}
              <ArrowRight size={16} />
            </button>
          ) : null}
        </div>
      </section>
    </div>
  );
}
