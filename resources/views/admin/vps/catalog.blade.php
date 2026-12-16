@extends('layouts.admin')

@section('title')
    VPS Catalogue
@endsection

@section('content-header')
    <h1>VPS Catalogue<small>Plans and operating-system images offered to users on the <code>/vps</code> deploy page.</small></h1>
    <ol class="breadcrumb">
        <li><a href="{{ route('admin.index') }}">Admin</a></li>
        <li><a href="{{ route('admin.vps') }}">Virtual Machines</a></li>
        <li class="active">Catalogue</li>
    </ol>
@endsection

@section('content')
    @php
        $kvm = (bool) ($capabilities['kvm'] ?? false);
        $helper = (bool) ($capabilities['available'] ?? false);
    @endphp

    <style>
        .vc-hero { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .vc-hero-card { position: relative; overflow: hidden; border: 1px solid rgba(255,255,255,.08); background: #0b1510; padding: 14px 16px; }
        .vc-hero-card:before { content: ''; position: absolute; inset: 0 auto 0 0; width: 2px; background: #8ce600; }
        .vc-hero-card.warn:before { background: #fbbf24; }
        .vc-hero-card.bad:before { background: #ef4444; }
        .vc-hero-label { font-size: 9px; letter-spacing: .18em; text-transform: uppercase; color: #7b8a80; font-weight: 700; }
        .vc-hero-value { margin-top: 5px; font-size: 18px; font-weight: 600; color: #e9f5ee; }
        .vc-hero-sub { margin-top: 3px; font-size: 10px; color: #6d7f74; }
        .vc-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 1100px) { .vc-grid { grid-template-columns: 1fr; } }
        .vc-panel { border: 1px solid rgba(255,255,255,.08); background: #0a120d; }
        .vc-panel-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; border-bottom: 1px solid rgba(255,255,255,.08); padding: 12px 14px; }
        .vc-panel-head h3 { margin: 0; font-size: 12px; letter-spacing: .16em; text-transform: uppercase; color: #cfe6d8; font-weight: 700; }
        .vc-panel-body { padding: 14px; }
        .vc-table { width: 100%; border-collapse: collapse; }
        .vc-table th { font-size: 8px; letter-spacing: .14em; text-transform: uppercase; color: #6d7f74; padding: 6px; text-align: left; border-bottom: 1px solid rgba(255,255,255,.08); }
        .vc-table td { padding: 8px 6px; border-bottom: 1px solid rgba(255,255,255,.05); font-size: 11px; color: #d7e6dc; vertical-align: middle; }
        .vc-table tr:last-child td { border-bottom: 0; }
        .vc-icon { width: 28px; height: 28px; object-fit: contain; background: #fff; padding: 3px; border-radius: 3px; }
        .vc-tag { display: inline-block; border: 1px solid rgba(255,255,255,.14); padding: 1px 6px; font-size: 8px; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: #9fb6a8; }
        .vc-tag.on { border-color: rgba(140,230,0,.4); color: #b6f265; }
        .vc-tag.off { border-color: rgba(239,68,68,.4); color: #f87171; }
        .vc-form label { display: block; font-size: 9px; letter-spacing: .12em; text-transform: uppercase; color: #8fa398; font-weight: 700; margin: 10px 0 4px; }
        .vc-form .form-control { background: #0b1510; border-color: rgba(255,255,255,.12); color: #e8f1ea; height: 32px; }
        .vc-form .form-control:focus { border-color: rgba(140,230,0,.45); box-shadow: none; }
        .vc-form textarea.form-control { height: 54px; resize: vertical; }
        .vc-form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .vc-form-row.three { grid-template-columns: 1fr 1fr 1fr; }
        .vc-actions { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 14px; }
        .vc-icon-preview { display: flex; align-items: center; gap: 10px; margin-top: 8px; }
        .vc-icon-preview img { width: 42px; height: 42px; object-fit: contain; background: #fff; padding: 4px; border: 1px solid rgba(255,255,255,.12); }
        .vc-empty { padding: 18px; text-align: center; color: #6d7f74; font-size: 11px; }
        .vc-hint { font-size: 10px; color: #6d7f74; margin-top: 4px; }
        .vc-alert { display: none; margin-bottom: 12px; padding: 9px 12px; border-left: 2px solid #8ce600; background: rgba(140,230,0,.08); color: #c8e9ad; font-size: 11px; }
        .vc-alert.error { border-left-color: #ef4444; background: rgba(239,68,68,.1); color: #fca5a5; }
        .vc-edit { color: #9fd46a; cursor: pointer; }
        .vc-del { color: #f87171; cursor: pointer; }
    </style>

    <div class="vc-hero">
        <div class="vc-hero-card"><div class="vc-hero-label">Plans</div><div class="vc-hero-value" id="planCount">{{ count($plans) }}</div><div class="vc-hero-sub">offered to clients</div></div>
        <div class="vc-hero-card"><div class="vc-hero-label">Operating systems</div><div class="vc-hero-value" id="imageCount">{{ count($images) }}</div><div class="vc-hero-sub">Linux + Windows</div></div>
        <div class="vc-hero-card {{ $helper ? '' : 'bad' }}"><div class="vc-hero-label">VPS helper</div><div class="vc-hero-value">{{ $helper ? 'Ready' : 'Offline' }}</div><div class="vc-hero-sub">{{ $helper ? 'QEMU reachable' : 'run venom:vps:install-helper' }}</div></div>
        <div class="vc-hero-card {{ $kvm ? '' : 'warn' }}"><div class="vc-hero-label">Acceleration</div><div class="vc-hero-value">{{ strtoupper($capabilities['accel'] ?? 'unknown') }}</div><div class="vc-hero-sub">{{ $kvm ? 'hardware KVM' : 'software TCG (no /dev/kvm)' }}</div></div>
    </div>

    <div class="vc-panel" style="margin-bottom:16px;">
        <div class="vc-panel-head">
            <h3>VPS deployment</h3>
            <span class="vc-tag {{ $deploy_enabled ? 'on' : 'off' }}" id="deployStateTag">{{ $deploy_enabled ? 'Enabled' : 'Disabled' }}</span>
        </div>
        <div class="vc-panel-body">
            <p class="vc-hint">Global kill switch for client VPS deployment. When disabled, nobody can queue a new machine; existing VMs keep running and can still be managed.</p>
            <button type="button" class="btn btn-sm btn-primary" id="deployToggleBtn" data-enabled="{{ $deploy_enabled ? '1' : '0' }}">{{ $deploy_enabled ? 'Disable deployments' : 'Enable deployments' }}</button>
        </div>
    </div>

    <div id="catalogAlert" class="vc-alert"></div>

    <div class="vc-grid">
        <section class="vc-panel">
            <div class="vc-panel-head">
                <h3><i class="fa fa-cubes"></i> Plans</h3>
                <button type="button" class="btn btn-xs btn-primary" id="newPlan"><i class="fa fa-plus"></i> New plan</button>
            </div>
            <div class="vc-panel-body">
                <table class="vc-table">
                    <thead><tr><th>Plan</th><th>Node</th><th>RAM</th><th>vCPU</th><th>Disk</th><th>Price</th><th>Visible</th><th></th></tr></thead>
                    <tbody id="planRows"></tbody>
                </table>
                <div class="vc-empty" id="planEmpty" style="display:none;">No plans yet. Create one to offer it to users.</div>

                <form id="planForm" class="vc-form" style="margin-top:18px;border-top:1px solid rgba(255,255,255,.08);padding-top:12px;">
                    <input type="hidden" name="id" id="planId">
                    <div class="vc-form-row">
                        <div><label for="planName">Name</label><input class="form-control" id="planName" name="name" placeholder="Starter" required></div>
                        <div><label for="planKey">Key</label><input class="form-control" id="planKey" name="key" placeholder="starter" required></div>
                    </div>
                    <label for="planNode">Node</label>
                    <select class="form-control" id="planNode" name="node_id">
                        <option value="">Any node (random / first available)</option>
                        @foreach ($nodes as $node)
                            <option value="{{ $node['id'] }}">{{ $node['location'] }} · {{ $node['name'] }}</option>
                        @endforeach
                    </select>
                    <p class="vc-hint">A node-bound plan only appears when that node is selected on the deploy page.</p>
                    <div class="vc-form-row three">
                        <div><label for="planMemory">RAM (MB)</label><input class="form-control" id="planMemory" name="memory_mb" type="number" min="256" value="1024" required></div>
                        <div><label for="planVcpu">vCPU</label><input class="form-control" id="planVcpu" name="vcpu" type="number" min="1" value="1" required></div>
                        <div><label for="planDisk">Disk (GB)</label><input class="form-control" id="planDisk" name="disk_gb" type="number" min="5" value="20" required></div>
                    </div>
                    <div class="vc-form-row three">
                        <div><label for="planPrice">Price (monthly)</label><input class="form-control" id="planPrice" name="price" type="number" step="0.01" min="0" placeholder="0.00"></div>
                        <div><label for="planCurrency">Currency</label><input class="form-control" id="planCurrency" name="currency" value="USD"></div>
                        <div><label for="planSort">Sort order</label><input class="form-control" id="planSort" name="sort_order" type="number" min="0" value="0"></div>
                    </div>
                    <label for="planDescription">Description</label>
                    <textarea class="form-control" id="planDescription" name="description" placeholder="Small apps, bots and test machines."></textarea>
                    <label style="display:flex;align-items:center;gap:7px;margin-top:10px;text-transform:none;letter-spacing:0;font-size:11px;color:#b9cbc0;">
                        <input type="checkbox" name="visible" id="planVisible" value="1" checked> Visible to clients
                    </label>
                    <div class="vc-actions">
                        <button type="submit" class="btn btn-sm btn-primary" id="planSave"><i class="fa fa-save"></i> Save plan</button>
                        <button type="button" class="btn btn-sm btn-default" id="planReset">Reset</button>
                    </div>
                </form>
            </div>
        </section>

        <section class="vc-panel">
            <div class="vc-panel-head">
                <h3><i class="fa fa-linux"></i> Operating systems</h3>
                <button type="button" class="btn btn-xs btn-primary" id="newImage"><i class="fa fa-plus"></i> New OS</button>
            </div>
            <div class="vc-panel-body">
                <table class="vc-table">
                    <thead><tr><th></th><th>OS</th><th>Type</th><th>Min RAM</th><th>Min disk</th><th>Visible</th><th></th></tr></thead>
                    <tbody id="imageRows"></tbody>
                </table>
                <div class="vc-empty" id="imageEmpty" style="display:none;">No operating systems yet. Add one with an icon and a cloud image URL.</div>

                <form id="imageForm" class="vc-form" style="margin-top:18px;border-top:1px solid rgba(255,255,255,.08);padding-top:12px;" enctype="multipart/form-data">
                    <input type="hidden" name="id" id="imageId">
                    <div class="vc-form-row">
                        <div><label for="imageName">Display name</label><input class="form-control" id="imageName" name="name" placeholder="Debian 12" required></div>
                        <div><label for="imageKey">Key</label><input class="form-control" id="imageKey" name="key" placeholder="debian-12" required></div>
                    </div>
                    <div class="vc-form-row">
                        <div>
                            <label for="imageOsType">OS type</label>
                            <select class="form-control" id="imageOsType" name="os_type">
                                <option value="linux">Linux (cloud-init, SSH)</option>
                                <option value="windows">Windows (RDP/VNC)</option>
                            </select>
                        </div>
                        <div><label for="imageImageKey">Helper image key</label><input class="form-control" id="imageImageKey" name="image" placeholder="debian-12" required></div>
                    </div>
                    <label for="imageUrl">Cloud image URL (qcow2/img/zip, https)</label>
                    <input class="form-control" id="imageUrl" name="image_url" placeholder="https://cloud.debian.org/...">
                    <p class="vc-hint">Leave empty for the built-in helper catalog (Debian/Ubuntu). Custom images are downloaded and converted by the root helper.</p>
                    <div class="vc-form-row">
                        <div><label for="imageMinMemory">Minimum RAM (MB)</label><input class="form-control" id="imageMinMemory" name="min_memory_mb" type="number" min="256" value="512" required></div>
                        <div><label for="imageMinDisk">Minimum disk (GB)</label><input class="form-control" id="imageMinDisk" name="min_disk_gb" type="number" min="5" value="10" required></div>
                    </div>
                    <div class="vc-form-row">
                        <div><label for="imageIcon">Icon URL</label><input class="form-control" id="imageIcon" name="icon" placeholder="https://... or /vps-icons/..."></div>
                        <div><label for="imageIconFile">Upload icon</label><input class="form-control" id="imageIconFile" name="icon_file" type="file" accept="image/png,image/jpeg,image/svg+xml,image/webp,image/gif"></div>
                    </div>
                    <div class="vc-icon-preview"><img id="iconPreview" alt="" src="" style="display:none;"><span class="vc-hint" id="iconHint">PNG, JPG, SVG, WEBP or GIF up to 1 MB.</span></div>
                    <label for="imageSortOrder">Sort order</label>
                    <input class="form-control" id="imageSortOrder" name="sort_order" type="number" min="0" value="0">
                    <label for="imageDescription">Description</label>
                    <textarea class="form-control" id="imageDescription" name="description" placeholder="Bookworm cloud image. Stable and lightweight."></textarea>
                    <label style="display:flex;align-items:center;gap:7px;margin-top:10px;text-transform:none;letter-spacing:0;font-size:11px;color:#b9cbc0;">
                        <input type="checkbox" name="visible" id="imageVisible" value="1" checked> Visible to clients
                    </label>
                    <div class="vc-actions">
                        <button type="submit" class="btn btn-sm btn-primary" id="imageSave"><i class="fa fa-save"></i> Save OS</button>
                        <button type="button" class="btn btn-sm btn-default" id="imageReset">Reset</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
@endsection

@section('footer-scripts')
    @parent
    <script>
        (function () {
            var csrf = '{{ csrf_token() }}';
            var plansUrl = '{{ route('admin.vps.catalog.plans.save') }}';
            var imagesUrl = '{{ route('admin.vps.catalog.images.save') }}';
            var dataUrl = '{{ route('admin.vps.catalog.data') }}';
            var toggleUrl = '{{ route('admin.vps.catalog.deploy-toggle') }}';
            var planDelete = '{{ url('/admin/vps/catalog/plans') }}';
            var imageDelete = '{{ url('/admin/vps/catalog/images') }}';
            var plans = @json($plans);
            var images = @json($images);

            function esc(value) {
                return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
                    return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
                });
            }

            function money(cents, currency) {
                if (cents === null || cents === undefined || cents === '') { return '—'; }
                var amount = Number(cents) / 100;
                return (currency || 'USD') + ' ' + amount.toFixed(2);
            }

            function alertBox(message, error) {
                var box = $('#catalogAlert').show().text(message).toggleClass('error', !!error);
                window.clearTimeout(alertBox.timer);
                alertBox.timer = window.setTimeout(function () { box.fadeOut(); }, 5000);
            }

            function renderPlans() {
                $('#planCount').text(plans.length);
                if (!plans.length) { $('#planRows').empty(); $('#planEmpty').show(); return; }
                $('#planEmpty').hide();
                $('#planRows').html(plans.map(function (plan) {
                    return '<tr data-id="' + plan.id + '">' +
                        '<td><strong>' + esc(plan.label) + '</strong><div class="vc-hint">' + esc(plan.key) + '</div></td>' +
                        '<td>' + (plan.node ? '<span class="vc-tag on">' + esc(plan.node) + '</span>' : '<span class="vc-tag">Any</span>') + '</td>' +
                        '<td>' + esc(plan.memory_mb) + ' MB</td>' +
                        '<td>' + esc(plan.vcpu) + '</td>' +
                        '<td>' + esc(plan.disk_gb) + ' GB</td>' +
                        '<td>' + esc(money(plan.price_cents, plan.currency)) + '</td>' +
                        '<td><span class="vc-tag ' + (plan.visible ? 'on' : 'off') + '">' + (plan.visible ? 'visible' : 'hidden') + '</span></td>' +
                        '<td style="white-space:nowrap;"><span class="vc-edit plan-edit" data-id="' + plan.id + '"><i class="fa fa-pencil"></i></span> ' +
                        '<span class="vc-del plan-del" data-id="' + plan.id + '"><i class="fa fa-trash"></i></span></td>' +
                        '</tr>';
                }).join(''));
            }

            function renderImages() {
                $('#imageCount').text(images.length);
                if (!images.length) { $('#imageRows').empty(); $('#imageEmpty').show(); return; }
                $('#imageEmpty').hide();
                $('#imageRows').html(images.map(function (image) {
                    var icon = image.icon
                        ? '<img class="vc-icon" src="' + esc(image.icon) + '" alt="">'
                        : '<span class="vc-icon" style="display:inline-block;background:#132018;"></span>';
                    return '<tr data-id="' + image.id + '">' +
                        '<td>' + icon + '</td>' +
                        '<td><strong>' + esc(image.label) + '</strong><div class="vc-hint">' + esc(image.key) + ' · ' + esc(image.image) + '</div></td>' +
                        '<td><span class="vc-tag">' + esc(image.os) + '</span></td>' +
                        '<td>' + esc(image.min_memory_mb) + ' MB</td>' +
                        '<td>' + esc(image.min_disk_gb) + ' GB</td>' +
                        '<td><span class="vc-tag ' + (image.visible ? 'on' : 'off') + '">' + (image.visible ? 'visible' : 'hidden') + '</span></td>' +
                        '<td style="white-space:nowrap;"><span class="vc-edit image-edit" data-id="' + image.id + '"><i class="fa fa-pencil"></i></span> ' +
                        '<span class="vc-del image-del" data-id="' + image.id + '"><i class="fa fa-trash"></i></span></td>' +
                        '</tr>';
                }).join(''));
            }

            function refresh() {
                $.getJSON(dataUrl).done(function (data) {
                    plans = data.plans || [];
                    images = data.images || [];
                    renderPlans();
                    renderImages();
                });
            }

            function resetPlan() {
                $('#planForm')[0].reset();
                $('#planId').val('');
                $('#planNode').val('');
                $('#planVisible').prop('checked', true);
                $('#planSave').html('<i class="fa fa-save"></i> Save plan');
            }

            function resetImage() {
                $('#imageForm')[0].reset();
                $('#imageId').val('');
                $('#imageVisible').prop('checked', true);
                $('#imageSave').html('<i class="fa fa-save"></i> Save OS');
                $('#iconPreview').hide();
            }

            $(document).on('click', '.plan-edit', function () {
                var plan = plans.filter(function (item) { return item.id === Number($(this).data('id')); }.bind(this))[0];
                if (!plan) { return; }
                $('#planId').val(plan.id);
                $('#planName').val(plan.label);
                $('#planKey').val(plan.key);
                $('#planNode').val(plan.node_id ? String(plan.node_id) : '');
                $('#planMemory').val(plan.memory_mb);
                $('#planVcpu').val(plan.vcpu);
                $('#planDisk').val(plan.disk_gb);
                $('#planPrice').val(plan.price_cents === null ? '' : (plan.price_cents / 100).toFixed(2));
                $('#planCurrency').val(plan.currency || 'USD');
                $('#planSort').val(plan.sort_order);
                $('#planDescription').val(plan.description);
                $('#planVisible').prop('checked', !!plan.visible);
                $('#planSave').html('<i class="fa fa-save"></i> Update plan');
                $('html, body').animate({scrollTop: $('#planForm').offset().top - 80}, 200);
            });

            $(document).on('click', '.plan-del', function () {
                var id = $(this).data('id');
                if (!confirm('Delete this plan? Existing VPS keep their resources.')) { return; }
                $.ajax({method: 'DELETE', url: planDelete + '/' + id, headers: {'X-CSRF-TOKEN': csrf}})
                    .done(function () { alertBox('Plan deleted.'); refresh(); })
                    .fail(function (xhr) { alertBox((xhr.responseJSON && xhr.responseJSON.message) || 'Could not delete the plan.', true); });
            });

            $(document).on('click', '.image-edit', function () {
                var id = Number($(this).data('id'));
                var image = images.filter(function (item) { return item.id === id; })[0];
                if (!image) { return; }
                $('#imageId').val(image.id);
                $('#imageName').val(image.label);
                $('#imageKey').val(image.key);
                $('#imageOsType').val(image.os);
                $('#imageImageKey').val(image.image);
                $('#imageUrl').val(image.image_url || '');
                $('#imageMinMemory').val(image.min_memory_mb);
                $('#imageMinDisk').val(image.min_disk_gb);
                $('#imageIcon').val(image.icon || '');
                $('#imageSortOrder').val(image.sort_order);
                $('#imageDescription').val(image.description);
                $('#imageVisible').prop('checked', !!image.visible);
                if (image.icon) { $('#iconPreview').attr('src', image.icon).show(); } else { $('#iconPreview').hide(); }
                $('#imageSave').html('<i class="fa fa-save"></i> Update OS');
                $('html, body').animate({scrollTop: $('#imageForm').offset().top - 80}, 200);
            });

            $(document).on('click', '.image-del', function () {
                var id = $(this).data('id');
                if (!confirm('Delete this operating system from the catalogue?')) { return; }
                $.ajax({method: 'DELETE', url: imageDelete + '/' + id, headers: {'X-CSRF-TOKEN': csrf}})
                    .done(function () { alertBox('Operating system deleted.'); refresh(); })
                    .fail(function (xhr) { alertBox((xhr.responseJSON && xhr.responseJSON.message) || 'Could not delete the OS.', true); });
            });

            $('#iconPreview, #imageIcon').on('load change', function () {});
            $('#imageIcon').on('input change', function () {
                var value = $(this).val();
                if (value) { $('#iconPreview').attr('src', value).show(); } else { $('#iconPreview').hide(); }
            });

            $('#newPlan').on('click', function () { resetPlan(); $('#planName').focus(); });
            $('#planReset').on('click', resetPlan);
            $('#newImage').on('click', function () { resetImage(); $('#imageName').focus(); });
            $('#imageReset').on('click', resetImage);

            $('#planForm').on('submit', function (event) {
                event.preventDefault();
                var button = $('#planSave').prop('disabled', true);
                $.ajax({
                    method: 'POST', url: plansUrl, dataType: 'json',
                    headers: {'X-CSRF-TOKEN': csrf},
                    data: $(this).serialize() + ($('#planVisible').is(':checked') ? '&visible=1' : '&visible=0')
                }).done(function () {
                    alertBox('Plan saved.');
                    resetPlan();
                    refresh();
                }).fail(function (xhr) {
                    var data = xhr.responseJSON || {};
                    alertBox(data.error || data.message || 'Could not save the plan.', true);
                }).always(function () { button.prop('disabled', false); });
            });

            $('#imageForm').on('submit', function (event) {
                event.preventDefault();
                var button = $('#imageSave').prop('disabled', true);
                var formData = new FormData(this);
                if ($('#imageVisible').is(':checked')) { formData.set('visible', '1'); } else { formData.set('visible', '0'); }
                $.ajax({
                    method: 'POST', url: imagesUrl, data: formData, dataType: 'json',
                    processData: false, contentType: false,
                    headers: {'X-CSRF-TOKEN': csrf}
                }).done(function () {
                    alertBox('Operating system saved.');
                    resetImage();
                    refresh();
                }).fail(function (xhr) {
                    var data = xhr.responseJSON || {};
                    alertBox(data.error || data.message || 'Could not save the OS. Check the image URL and icon.', true);
                }).always(function () { button.prop('disabled', false); });
            });

            $('#deployToggleBtn').on('click', function () {
                var btn = $(this);
                var next = btn.attr('data-enabled') !== '1';
                btn.prop('disabled', true);
                $.ajax({
                    method: 'POST', url: toggleUrl, dataType: 'json',
                    data: {enabled: next ? '1' : '0'},
                    headers: {'X-CSRF-TOKEN': csrf}
                }).done(function (data) {
                    var on = !!data.deploy_enabled;
                    btn.attr('data-enabled', on ? '1' : '0').text(on ? 'Disable deployments' : 'Enable deployments');
                    $('#deployStateTag').removeClass('on off').addClass(on ? 'on' : 'off').text(on ? 'Enabled' : 'Disabled');
                    alertBox(on ? 'VPS deployment enabled.' : 'VPS deployment disabled.');
                }).fail(function () {
                    alertBox('Could not change the VPS deployment state.', true);
                }).always(function () { btn.prop('disabled', false); });
            });

            renderPlans();
            renderImages();
        })();
    </script>
@endsection
