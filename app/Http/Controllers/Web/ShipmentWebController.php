<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Models\Carrier;
use App\Models\Location;
use App\Models\User;
use App\Services\ShipmentService;
use App\Services\EtaService;
use App\Services\WeatherService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ShipmentWebController extends Controller
{
    protected ShipmentService $shipmentService;
    protected EtaService $etaService;
    protected WeatherService $weatherService;

    public function __construct(
        ShipmentService $shipmentService, 
        EtaService $etaService,
        WeatherService $weatherService
    ) {
        $this->shipmentService = $shipmentService;
        $this->etaService = $etaService;
        $this->weatherService = $weatherService;
    }

    public function publicHome(Request $request)
    {
        $mode = $request->get('mode', 'ALL');
        $search = trim((string) $request->get('q', ''));

        $searchableShipments = Shipment::with(['origin', 'destination', 'carrier'])
            ->select([
                'id',
                'shipment_number',
                'transport_type',
                'cargo_type',
                'vessel_or_flight',
                'container_or_awb',
                'total_weight_kg',
                'estimated_arrival',
                'current_status',
                'is_delayed',
                'delay_hours',
                'current_location_name',
                'origin_id',
                'destination_id',
                'carrier_id',
            ])
            ->latest('id')
            ->get();

        $filtered = $searchableShipments;
        if ($search !== '') {
            $filtered = $filtered->filter(function ($s) use ($search) {
                return mb_stripos((string) $s->shipment_number, $search) !== false
                    || mb_stripos((string) $s->cargo_type, $search) !== false
                    || mb_stripos((string) $s->vessel_or_flight, $search) !== false
                    || mb_stripos((string) $s->container_or_awb, $search) !== false;
            });
        }

        if (in_array($mode, ['SEA', 'AIR', 'LAND'], true)) {
            $filtered = $filtered->where('transport_type', $mode);
        } elseif ($mode === 'DELAYED') {
            $filtered = $filtered->where('is_delayed', true);
        }

        $featuredShipments = $filtered->sortBy('id')->take(9)->values();

        $quoteLocations = Location::orderBy('country')->orderBy('city')->get();
        $globalPorts = $quoteLocations->sortBy('id')->take(9)->values();

        $networkStats = [
            'totalShipments' => $searchableShipments->count(),
            'activeTransit' => $searchableShipments->where('current_status', 'IN_TRANSIT')->count(),
            'portsCount' => $quoteLocations->count(),
            'carriersCount' => Carrier::where('is_active', true)->count(),
        ];

        return view('public.home', compact(
            'featuredShipments',
            'searchableShipments',
            'networkStats',
            'globalPorts',
            'quoteLocations',
            'mode',
            'search'
        ));
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $query = Shipment::with(['customer', 'carrier', 'origin', 'destination']);

        if ($user && $user->isCustomer()) {
            $query->where('customer_id', $user->id);
        }

        // Search & Filter
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(function ($q) use ($s) {
                $q->where('shipment_number', 'like', "%{$s}%")
                  ->orWhere('cargo_type', 'like', "%{$s}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('current_status', $request->status);
        }

        if ($request->filled('carrier_id')) {
            $query->where('carrier_id', $request->carrier_id);
        }

        if ($request->filled('delayed')) {
            $query->where('is_delayed', $request->delayed === '1');
        }

        $shipments = $query->latest()->paginate(10)->withQueryString();
        $carriers = Carrier::where('is_active', true)->get();

        $searchOptions = Shipment::query()
            ->when($user && $user->isCustomer(), fn($q) => $q->where('customer_id', $user->id))
            ->with(['origin', 'destination', 'carrier'])
            ->select(['id', 'shipment_number', 'cargo_type', 'vessel_or_flight', 'current_status', 'transport_type', 'origin_id', 'destination_id', 'carrier_id'])
            ->latest('id')
            ->take(30)
            ->get();

        return view('shipments.index', compact('shipments', 'carriers', 'searchOptions'));
    }

    public function exportCsv(Request $request)
    {
        $user = Auth::user();
        $query = Shipment::query()->with(['carrier', 'origin', 'destination', 'customer']);

        if ($user && $user->isCustomer()) {
            $query->where('customer_id', $user->id);
        }

        if ($request->filled('carrier_id')) {
            $query->where('carrier_id', $request->carrier_id);
        }

        if ($request->filled('status')) {
            $query->where('current_status', $request->status);
        }

        if ($request->filled('transport_type')) {
            $query->where('transport_type', $request->transport_type);
        }

        if ($request->filled('delayed') && $request->delayed == '1') {
            $query->where('is_delayed', true);
        }

        if ($request->filled('search')) {
            $term = $request->search;
            $query->where(function ($q) use ($term) {
                $q->where('shipment_number', 'like', "%{$term}%")
                  ->orWhere('cargo_type', 'like', "%{$term}%")
                  ->orWhere('vessel_or_flight', 'like', "%{$term}%")
                  ->orWhere('container_or_awb', 'like', "%{$term}%");
            });
        }

        $shipments = $query->latest('id')->get();
        $filename = 'cargotrace-manifest-' . date('Ymd-His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($shipments) {
            $file = fopen('php://output', 'w');
            // Write UTF-8 BOM so Microsoft Excel correctly renders accents & symbols
            fputs($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'No. Resi (Shipment No)',
                'Pelanggan (Shipper)',
                'Armada (Carrier)',
                'Moda (Mode)',
                'Nama Kapal / Penerbangan (Vessel / Flight)',
                'No. Kontainer / AWB',
                'Pelabuhan Asal (Origin)',
                'Pelabuhan Tujuan (Destination)',
                'Komoditas (Cargo Type)',
                'Berat Kotor (Total Weight kg)',
                'Volume (CBM)',
                'Jadwal Keberangkatan (ETD)',
                'Jadwal Tiba (ETA)',
                'Status Terkini (Current Status)',
                'Keterlambatan (Delayed)',
                'Penerima (Consignee)',
            ]);

            foreach ($shipments as $s) {
                fputcsv($file, [
                    $s->shipment_number,
                    $s->customer->name ?? ($s->customer->company ?? 'N/A'),
                    $s->carrier->name ?? 'N/A',
                    $s->transport_type,
                    $s->vessel_or_flight ?? '-',
                    $s->container_or_awb ?? '-',
                    ($s->origin->name ?? '') . ' (' . ($s->origin->code ?? '') . ')',
                    ($s->destination->name ?? '') . ' (' . ($s->destination->code ?? '') . ')',
                    $s->cargo_type ?? 'General Cargo',
                    $s->total_weight_kg ?? 0,
                    $s->total_volume_cbm ?? 0,
                    $s->expected_departure ? $s->expected_departure->format('Y-m-d H:i') : '-',
                    $s->estimated_arrival ? $s->estimated_arrival->format('Y-m-d H:i') : '-',
                    $s->statusLabel(),
                    $s->is_delayed ? 'Ya (' . $s->delay_hours . ' Jam)' : 'Tidak',
                    $s->receiver_name ?? '-',
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function create()
    {
        $user = Auth::user();
        if ($user->isCustomer()) {
            abort(403, 'Unauthorized action.');
        }

        $customers = User::where('role', 'customer')->get();
        $carriers = Carrier::where('is_active', true)->get();
        $locations = Location::all();

        return view('shipments.create', compact('customers', 'carriers', 'locations'));
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        if ($user->isCustomer()) {
            abort(403, 'Unauthorized action.');
        }

        $validated = $request->validate([
            'shipment_number' => 'nullable|string|unique:shipments,shipment_number',
            'customer_id' => 'required|exists:users,id',
            'carrier_id' => 'required|exists:carriers,id',
            'origin_id' => 'required|exists:locations,id',
            'destination_id' => 'required|exists:locations,id|different:origin_id',
            'transport_type' => 'required|in:SEA,AIR,LAND',
            'cargo_type' => 'required|string|max:255',
            'vessel_or_flight' => 'nullable|string|max:120',
            'container_or_awb' => 'nullable|string|max:100',
            'receiver_name' => 'nullable|string|max:150',
            'total_weight_kg' => 'required|numeric|min:0.1',
            'total_volume_cbm' => 'nullable|numeric|min:0.01',
            'expected_departure' => 'required|date',
            'expected_arrival' => 'required|date|after_or_equal:expected_departure',
            'estimated_arrival' => 'nullable|date',
            'notes' => 'nullable|string',
            'item_name' => 'nullable|string',
            'quantity' => 'nullable|integer',
            'package_type' => 'nullable|string',
        ]);

        DB::beginTransaction();
        try {
            $originLoc = Location::find($validated['origin_id']);
            $validated['current_latitude'] = $originLoc->latitude;
            $validated['current_longitude'] = $originLoc->longitude;
            $validated['current_location_name'] = $originLoc->name;

            $shipment = $this->shipmentService->createShipment($validated, $user);

            // Add single item if filled
            if (!empty($validated['item_name'])) {
                $shipment->items()->create([
                    'item_name' => $validated['item_name'],
                    'quantity' => $validated['quantity'] ?? 1,
                    'package_type' => $validated['package_type'] ?? 'Standard Package',
                    'weight_kg' => $validated['total_weight_kg'],
                    'volume_cbm' => $validated['total_volume_cbm'],
                ]);
            }

            // Create initial CREATED tracking event
            $shipment->trackingEvents()->create([
                'event_status' => 'CREATED',
                'location_id' => $originLoc->id,
                'location_name' => $originLoc->name,
                'latitude' => $originLoc->latitude,
                'longitude' => $originLoc->longitude,
                'event_time' => now(),
                'description' => 'Shipment registered and queued for booking.',
                'created_by_user_id' => $user->id,
            ]);

            DB::commit();

            return redirect()->route('shipments.show', $shipment->id)
                ->with('success', __('ui.flash.shipment_created', ['number' => $shipment->shipment_number]));
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->withInput()->with('error', __('ui.flash.shipment_create_err', ['msg' => $e->getMessage()]));
        }
    }

    public function show($id)
    {
        $user = Auth::user();
        $shipment = Shipment::with([
            'customer',
            'carrier',
            'origin',
            'destination',
            'items',
            'trackingEvents.location',
            'exceptions.reporter',
            'exceptions.resolver',
        ])->findOrFail($id);

        if ($user && $user->isCustomer() && $shipment->customer_id !== $user->id) {
            abort(403, 'Unauthorized access to this shipment.');
        }

        // Live Weather at current coordinates and ports (parallel batch)
        $weatherBatch = $this->weatherService->getWeatherBatch([
            'current' => ($shipment->current_latitude && $shipment->current_longitude)
                ? [$shipment->current_latitude, $shipment->current_longitude]
                : null,
            'origin' => [$shipment->origin->latitude, $shipment->origin->longitude],
            'dest' => [$shipment->destination->latitude, $shipment->destination->longitude],
        ]);
        $weather = $weatherBatch['current'];
        $originWeather = $weatherBatch['origin'];
        $destWeather = $weatherBatch['dest'];

        $allLocations = Location::all();

        return view('shipments.show', compact('shipment', 'weather', 'originWeather', 'destWeather', 'allLocations'));
    }

    public function publicTrack(Request $request)
    {
        $resolved = $this->resolvePublicShipment($request);
        if (!$resolved instanceof Shipment) {
            return $resolved;
        }
        $shipment = $resolved;

        $weatherBatch = $this->weatherService->getWeatherBatch([
            'current' => ($shipment->current_latitude && $shipment->current_longitude)
                ? [$shipment->current_latitude, $shipment->current_longitude]
                : null,
            'origin' => [$shipment->origin->latitude, $shipment->origin->longitude],
            'dest' => [$shipment->destination->latitude, $shipment->destination->longitude],
        ]);
        $weather = $weatherBatch['current'];
        $originWeather = $weatherBatch['origin'];
        $destWeather = $weatherBatch['dest'];

        return view('public.track', compact('shipment', 'weather', 'originWeather', 'destWeather'));
    }

    /**
     * Render a printable Electronic Bill of Lading / Official Waybill for an authorized customer or staff.
     * Public guests are redirected to login because a Bill of Lading is a legally binding title document.
     */
    public function publicWaybill(Request $request)
    {
        if (!Auth::check()) {
            return redirect()->guest(route('login'))
                ->with('warning', __('ui.waybill.auth_required'));
        }

        $resolved = $this->resolvePublicShipment($request);
        if (!$resolved instanceof Shipment) {
            return $resolved;
        }

        $user = Auth::user();
        if ($user->isCustomer() && $resolved->customer_id !== $user->id) {
            abort(403, __('ui.waybill.unauthorized_customer'));
        }

        return view('public.waybill', ['shipment' => $resolved]);
    }

    /**
     * Resolve shipment by tracking number for public tracking or printable waybill views.
     */
    private function resolvePublicShipment(Request $request): Shipment|\Illuminate\Http\RedirectResponse
    {
        $number = trim((string) $request->input('number', ''));
        if ($number === '') {
            return redirect()->route('home')->with('error', __('ui.flash.enter_number'));
        }

        $shipment = Shipment::with([
            'customer',
            'carrier',
            'origin',
            'destination',
            'items',
            'trackingEvents.location',
            'exceptions',
        ])->where('shipment_number', $number)->first();

        if (!$shipment) {
            return redirect()->route('home')->with('error', __('ui.flash.not_found', ['number' => $number]));
        }

        return $shipment;
    }

    public function destroy($id)
    {
        $user = Auth::user();
        if (!$user->isAdmin()) {
            abort(403, 'Only administrators can delete shipments.');
        }

        $shipment = Shipment::findOrFail($id);
        $shipment->delete();

        return redirect()->route('shipments.index')->with('success', __('ui.flash.shipment_deleted'));
    }
}

