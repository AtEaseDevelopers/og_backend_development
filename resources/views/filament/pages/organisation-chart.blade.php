<x-filament-panels::page>
    {{-- Organisation Chart (user, 14 Dec 2026): each company's own chart, drawn like a drawing board. View first; an
         admin role presses Edit (beside Print), drags the tools and the boxes anywhere, types over the texts, joins two
         with a line (the green dot under one, then the other) and presses Save. See Concerns\HasCompanyOrgChart. --}}
    <style>
        .og-bar { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin-top: -.75rem; margin-bottom: .75rem; }
        .oc-select { height: 2.25rem; min-width: 11rem; padding: 0 2rem 0 .75rem; font-size: .875rem; border: 1px solid rgb(209 213 219); border-radius: .5rem; background-color: #fff; color: inherit; }
        .og-btn { height: 2.25rem; padding: 0 .9rem; font-size: .82rem; font-weight: 600; border: 1px solid rgb(209 213 219); border-radius: .5rem; background: #fff; }
        .og-btn-main { background: rgb(37 99 235); border-color: rgb(37 99 235); color: #fff; }
        .og-btn[disabled] { opacity: .6; }
        .og-note { font-size: .8rem; color: rgb(100 116 139); }
        .og-right { margin-left: auto; display: flex; gap: .5rem; }
        .og-work { display: flex; align-items: flex-start; gap: .75rem; }
        .og-palette { position: sticky; top: 5rem; flex: none; width: 10.5rem; padding: .6rem; border: 1px solid rgb(229 231 235); border-radius: .75rem; background: #fff; display: grid; gap: .55rem; }
        .og-palette-head { font-size: .72rem; font-weight: 600; color: rgb(100 116 139); }
        .og-tool { cursor: grab; }
        .og-tool span { display: block; border: 1px solid rgb(51 65 85); font-size: .7rem; text-align: center; color: rgb(15 23 42); background: #fff; }
        .og-tool b { display: block; padding: .15rem .3rem; background: rgb(226 232 240); border-bottom: 1px solid rgb(51 65 85); }
        .og-tool i { display: block; padding: .15rem .3rem; font-style: normal; color: rgb(100 116 139); }
        .og-tool .og-tool-dept b { background: rgb(15 23 42); color: #fff; }
        .og-sheet { flex: 1; min-width: 0; border: 1px solid rgb(229 231 235); border-radius: .75rem; background: #fff; color: rgb(15 23 42); padding: 1rem; overflow: auto; }
        .og-sheet, .og-sheet * { text-transform: uppercase; }
        .og-title { text-align: center; font-weight: 700; font-size: 1rem; line-height: 1.4; margin-bottom: .8rem; }
        .og-canvas { position: relative; margin: 0 auto; }
        .og-canvas.og-editing { background-image: radial-gradient(rgb(203 213 225) 1px, transparent 1px); background-size: 20px 20px; }
        .og-lines { position: absolute; inset: 0; width: 100%; height: 100%; pointer-events: none; overflow: visible; }
        .og-lines path { fill: none; stroke: rgb(51 65 85); stroke-width: 1.5; }
        .og-lines .og-preview { stroke: rgb(22 163 74); stroke-dasharray: 5 4; }
        .og-node { position: absolute; z-index: 1; }
        .og-editing .og-node { padding-top: 1rem; }
        .og-grab { position: absolute; top: 0; left: 0; right: 0; height: 1rem; display: flex; align-items: center; justify-content: center; font-size: .7rem; line-height: 1; color: rgb(100 116 139); background: rgb(241 245 249); border: 1px solid rgb(203 213 225); border-bottom: 0; border-radius: .3rem .3rem 0 0; cursor: move; user-select: none; }
        .og-trash { position: absolute; top: 0; right: .15rem; height: 1rem; color: rgb(220 38 38); cursor: pointer; }
        .og-trash svg { width: .8rem; height: .8rem; }
        .og-boxes { display: flex; gap: .6rem; position: relative; }
        .og-box { min-width: 10rem; border: 1px solid rgb(51 65 85); font-size: .74rem; text-align: center; background: #fff; }
        .og-box-title { position: relative; padding: .2rem .5rem; font-weight: 700; background: rgb(226 232 240); border-bottom: 1px solid rgb(51 65 85); }
        .og-box-name { padding: .2rem .5rem; }
        .og-staff { white-space: pre-line; }
        .og-staff-note { display: block; font-size: .6rem; color: rgb(100 116 139); text-transform: none; }
        .og-dept { border-collapse: collapse; font-size: .72rem; min-width: 17rem; background: #fff; }
        .og-dept th { padding: .22rem .5rem; background: rgb(15 23 42); color: #fff; font-weight: 700; text-align: center; border: 1px solid rgb(15 23 42); }
        .og-dept td { position: relative; padding: .16rem .45rem; border: 1px solid rgb(51 65 85); text-align: left; white-space: nowrap; }
        .og-dept .og-group td { background: rgb(226 232 240); font-weight: 700; text-align: center; }
        .og-dept .og-add td { padding: 0 .45rem; border-style: dashed; text-align: center; }
        .og-dept .og-add button { font-size: .66rem; color: rgb(37 99 235); }
        .og-in { max-width: 100%; padding: 0 .15rem; border: 0; border-radius: .2rem; background: transparent; color: inherit; font: inherit; text-align: inherit; outline: none; }
        .og-in:hover { background: rgb(254 249 195); color: rgb(15 23 42); }
        .og-in:focus { background: #fff; color: rgb(15 23 42); box-shadow: 0 0 0 2px rgb(59 130 246); }
        .og-in::placeholder { color: rgb(148 163 184); font-weight: 400; }
        .og-x { margin-left: .2rem; padding: 0 .15rem; font-weight: 700; line-height: 1; color: rgb(220 38 38); opacity: 0; }
        .og-dept tr:hover .og-x, .og-box:hover .og-x, .og-x:focus { opacity: 1; }
        .og-dot { position: absolute; left: 50%; bottom: -.45rem; z-index: 3; width: .9rem; height: .9rem; margin-left: -.45rem; border: 2px solid #fff; border-radius: 999px; background: rgb(22 163 74); box-shadow: 0 0 0 1px rgb(22 163 74); cursor: crosshair; opacity: 0; transition: opacity .1s; }
        .og-node:hover .og-dot, .og-from .og-dot { opacity: 1; }
        .og-from .og-dot { background: rgb(234 88 12); box-shadow: 0 0 0 3px rgb(253 186 116); }
        .og-target { cursor: crosshair; }
        .og-target::before { content: ''; position: absolute; left: 50%; top: .55rem; z-index: 3; width: .9rem; height: .9rem; margin-left: -.45rem; border: 2px solid #fff; border-radius: 999px; background: rgb(37 99 235); box-shadow: 0 0 0 1px rgb(37 99 235); }
        .og-target:hover { outline: 3px solid rgb(59 130 246); outline-offset: 2px; }
        .og-cut { position: absolute; z-index: 2; width: 1rem; height: 1rem; margin: -.5rem 0 0 -.5rem; border: 1px solid rgb(220 38 38); border-radius: 999px; background: #fff; color: rgb(220 38 38); font-size: .7rem; font-weight: 700; line-height: 1; opacity: 0; transition: opacity .1s; }
        /* a line's x: under the mouse, with some room around it so it is easy to find */
        .og-cut::after { content: ''; position: absolute; inset: -.6rem; }
        .og-cut:hover, .og-cut:focus { opacity: 1; }
        .dark .og-btn, .dark .oc-select { background-color: rgb(31 41 55 / .6); border-color: rgb(75 85 99); color: rgb(226 232 240); }
        .dark .og-btn-main { background: rgb(37 99 235); border-color: rgb(37 99 235); color: #fff; }
        .dark .og-palette { background: rgb(17 24 39); border-color: rgb(55 65 81); }
        .dark .og-palette-head { color: rgb(148 163 184); }
        @media print {
            .fi-sidebar, .fi-topbar, .fi-header, .fi-breadcrumbs, .og-bar, .og-palette, .og-grab, .og-dot, .og-cut, .og-x, .og-add { display: none !important; }
            .fi-main, .fi-main-ctn, .fi-layout { margin: 0 !important; padding: 0 !important; max-width: none !important; }
            .og-sheet { border: 0; overflow: visible; padding: 0; }
            @page { size: A4 landscape; margin: 8mm; }
        }
    </style>

    <script>
        window.ogChart = window.ogChart || function (data, canEdit) {
            return {
                chart: { nodes: data.nodes, links: data.links },
                staff: data.staff || {},   // the users put in each box or row on the user form: they show by themselves
                names(p) { return (this.staff[p.id] || []).join('\n'); },
                isDefault: data.default,
                canEdit: canEdit,
                editing: false,
                saving: false,
                before: null,   // the chart as it was when Edit was pressed (Cancel goes back to it)
                sizes: {},      // each part's width and height on the page, for the lines
                move: null,     // the part being dragged
                from: null,     // the part a line is being drawn from
                mouse: null,
                tool: null,
                init() {
                    this.$nextTick(() => this.measure());
                    window.addEventListener('resize', () => this.measure());
                },
                uid() { return 'n' + Date.now().toString(36) + Math.floor(Math.random() * 46656).toString(36); },
                snap(v) { return Math.max(0, Math.round(v / 10) * 10); },
                startEdit() { this.before = JSON.stringify(this.chart); this.editing = true; },
                cancel() { this.chart = JSON.parse(this.before); this.editing = false; this.from = null; },
                async save() {
                    this.saving = true;
                    try {
                        await this.$wire.saveChart(JSON.parse(JSON.stringify(this.chart)));
                        this.isDefault = false;
                        this.editing = false;
                        this.from = null;
                    } finally { this.saving = false; }
                },
                measure() {
                    if (! this.$refs.canvas) return;
                    const sizes = {};
                    this.$refs.canvas.querySelectorAll('[data-node]').forEach(el => { sizes[el.dataset.node] = { w: el.offsetWidth, h: el.offsetHeight }; });
                    this.sizes = sizes;
                },
                sizeOf(id) { return this.sizes[id] || { w: 180, h: 50 }; },
                get area() {
                    let w = 700, h = 260;
                    for (const n of this.chart.nodes) { const z = this.sizeOf(n.id); w = Math.max(w, n.x + z.w + 50); h = Math.max(h, n.y + z.h + 40); }
                    return { w, h };
                },
                node(id) { return this.chart.nodes.find(n => n.id === id); },
                // a line leaves the bottom centre of a part and arrives at the top centre of the other
                ends(l) {
                    const a = this.node(l.from), b = this.node(l.to);
                    if (! a || ! b) return null;
                    const za = this.sizeOf(a.id), zb = this.sizeOf(b.id);
                    const s = { x: a.x + za.w / 2, y: a.y + za.h }, e = { x: b.x + zb.w / 2, y: b.y };
                    // nearly one above the other: a straight line, no small step (user, 14 Dec 2026) - it arrives a
                    // little off the centre, never off the part
                    if (Math.abs(s.x - e.x) <= Math.min(40, zb.w / 2 - 8)) e.x = s.x;
                    // the lines of one part turn at one height: just above the highest part they go to. A part moved
                    // lower only gets a longer line down (user, 14 Dec 2026)
                    let mid = e.y - 16;
                    for (const o of this.chart.links) {
                        const t = o.from === l.from ? this.node(o.to) : null;
                        if (t && t.y - 16 >= s.y + 6) mid = Math.min(mid, t.y - 16);
                    }
                    if (mid < s.y + 6) mid = (s.y + e.y) / 2;
                    return { s, e, mid };
                },
                get lines() {
                    return this.chart.links.map(l => { const p = this.ends(l); return p ? `M${p.s.x} ${p.s.y}V${p.mid}H${p.e.x}V${p.e.y}M${p.e.x - 4} ${p.e.y - 6}L${p.e.x} ${p.e.y}L${p.e.x + 4} ${p.e.y - 6}` : ''; }).join('');
                },
                get preview() {
                    const a = this.from ? this.node(this.from) : null;
                    if (! a || ! this.mouse) return '';
                    const z = this.sizeOf(a.id);
                    return `M${a.x + z.w / 2} ${a.y + z.h}L${this.mouse.x} ${this.mouse.y}`;
                },
                cutAt(l) { const p = this.ends(l); return p ? `left:${(p.s.x + p.e.x) / 2}px;top:${p.mid}px` : 'display:none'; },
                grab(e, n) { this.move = { n, dx: e.clientX - n.x, dy: e.clientY - n.y }; e.preventDefault(); },
                moved(e) {
                    if (this.move) { this.move.n.x = this.snap(e.clientX - this.move.dx); this.move.n.y = this.snap(e.clientY - this.move.dy); }
                    if (this.from && this.$refs.canvas) { const r = this.$refs.canvas.getBoundingClientRect(); this.mouse = { x: e.clientX - r.left, y: e.clientY - r.top }; }
                },
                // a part let go: when it is nearly under or over a part it has a line with, it is put exactly in line
                settle() {
                    const n = this.move ? this.move.n : null;
                    this.move = null;
                    if (! n) return;
                    const centre = id => { const o = this.node(id); return o ? o.x + this.sizeOf(id).w / 2 : null; };
                    const mine = centre(n.id);
                    for (const l of this.chart.links) {
                        const other = l.from === n.id ? l.to : (l.to === n.id ? l.from : null);
                        const c = other ? centre(other) : null;
                        if (c !== null && Math.abs(c - mine) <= 30) { n.x = Math.max(0, Math.round(c - this.sizeOf(n.id).w / 2)); break; }
                    }
                },
                // a tool dropped on the board: a new part where it was dropped
                dropTool(e) {
                    if (! this.tool || ! this.editing) return;
                    const r = this.$refs.canvas.getBoundingClientRect();
                    const at = { id: this.uid(), x: this.snap(e.clientX - r.left - 80), y: this.snap(e.clientY - r.top - 20) };
                    this.chart.nodes.push(this.tool === 'department'
                        ? { ...at, type: 'department', title: 'Department', groups: [{ name: '', members: [{ id: this.uid(), name: '', title: '' }] }] }
                        : { ...at, type: 'position', boxes: [{ id: this.uid(), title: 'Position', name: '' }] });
                    this.tool = null;
                },
                remove(n) {
                    this.chart.nodes = this.chart.nodes.filter(x => x.id !== n.id);
                    this.chart.links = this.chart.links.filter(l => l.from !== n.id && l.to !== n.id);
                    if (this.from === n.id) this.from = null;
                },
                // the green dot: start a line here, or stop
                dot(n) { this.from = this.from === n.id ? null : n.id; this.mouse = null; },
                // a part clicked while a line is being drawn: the line ends here - one line between two at most
                pick(n) {
                    if (! this.from || this.from === n.id) return;
                    const a = this.from, b = n.id;
                    if (! this.chart.links.some(l => (l.from === a && l.to === b) || (l.from === b && l.to === a))) this.chart.links.push({ from: a, to: b });
                    this.from = null;
                },
                cut(l) { this.chart.links = this.chart.links.filter(x => x !== l); },
                wide(v, min) { return Math.max(min, String(v || '').length + 1); },
            };
        };
    </script>

    @php($companyId = $this->chartCompanyId())
    <div wire:ignore wire:key="og-chart-{{ $companyId }}" x-data="ogChart(@js($this->chartData()), @js($this->canEditChart()))"
        x-effect="JSON.stringify(chart); editing; $nextTick(() => measure())"
        x-on:mousemove.window="moved($event)" x-on:mouseup.window="settle()" x-on:keydown.escape.window="from = null">
        <div class="og-bar">
            <select class="oc-select" wire:change="$set('chartCompany', $event.target.value)" aria-label="Company" x-bind:disabled="editing">
                @foreach ($this->companyOptions() as $id => $label)<option value="{{ $id }}" @selected((int) $id === $companyId)>{{ $label }}</option>@endforeach
            </select>
            <span class="og-note" x-show="isDefault && ! editing">Default format: this company has no chart yet.</span>
            <span class="og-note" x-show="from" x-cloak>Click the box this line goes to. Esc to stop.</span>
            <div class="og-right">
                <template x-if="canEdit && ! editing"><button type="button" class="og-btn og-btn-main" x-on:click="startEdit()">Edit</button></template>
                <template x-if="editing"><button type="button" class="og-btn" x-on:click="cancel()" x-bind:disabled="saving">Cancel</button></template>
                <template x-if="editing"><button type="button" class="og-btn og-btn-main" x-on:click="save()" x-bind:disabled="saving" x-text="saving ? 'Saving…' : 'Save'"></button></template>
                <button type="button" class="og-btn" onclick="window.print()">Print</button>
            </div>
        </div>

        <div class="og-work">
            <template x-if="editing">
                <aside class="og-palette">
                    <div class="og-palette-head">Drag onto the chart</div>
                    <div class="og-tool" draggable="true" x-on:dragstart="tool = 'position'; $event.dataTransfer.setData('text/plain', 'og')"><span><b>Position</b><i>Name</i></span></div>
                    <div class="og-tool" draggable="true" x-on:dragstart="tool = 'department'; $event.dataTransfer.setData('text/plain', 'og')"><span class="og-tool-dept"><b>Department</b><i>Name · Position</i></span></div>
                </aside>
            </template>

            <div class="og-sheet">
                <div class="og-title">{{ $this->chartCompanyName() }}<br>Organizational Chart</div>
                <div class="og-canvas" x-ref="canvas" x-bind:class="{ 'og-editing': editing }" x-bind:style="`width:${area.w}px;height:${area.h}px`"
                    x-on:dragover.prevent x-on:drop.prevent="dropTool($event)" x-on:click.self="from = null">
                    <svg class="og-lines"><path x-bind:d="lines"></path><path class="og-preview" x-bind:d="preview"></path></svg>

                    <template x-for="(l, li) in chart.links" :key="l.from + '>' + l.to">
                        <button type="button" class="og-cut" x-bind:style="editing ? cutAt(l) : 'display:none'" x-on:click.stop="cut(l)" title="Remove this line">×</button>
                    </template>

                    <template x-for="n in chart.nodes" :key="n.id">
                        <div class="og-node" x-bind:data-node="n.id" x-bind:style="`left:${n.x}px;top:${n.y}px`"
                            x-bind:class="{ 'og-from': from === n.id, 'og-target': from && from !== n.id }" x-on:click="pick(n)">
                            <template x-if="editing">
                                <div class="og-grab" x-on:mousedown="grab($event, n)" title="Drag to move">⠿
                                    <button type="button" class="og-trash" x-on:mousedown.stop x-on:click.stop="remove(n)" title="Remove">
                                        <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8.75 1A2.75 2.75 0 0 0 6 3.75v.443c-.795.077-1.584.176-2.365.298a.75.75 0 1 0 .23 1.482l.149-.022.841 10.518A2.75 2.75 0 0 0 7.596 19h4.807a2.75 2.75 0 0 0 2.742-2.53l.841-10.52.149.023a.75.75 0 0 0 .23-1.482A41.03 41.03 0 0 0 14 4.193V3.75A2.75 2.75 0 0 0 11.25 1h-2.5ZM10 4c.84 0 1.673.025 2.5.075V3.75c0-.69-.56-1.25-1.25-1.25h-2.5c-.69 0-1.25.56-1.25 1.25v.325C8.327 4.025 9.16 4 10 4ZM8.58 7.72a.75.75 0 0 0-1.5.06l.3 7.5a.75.75 0 1 0 1.5-.06l-.3-7.5Zm4.34.06a.75.75 0 1 0-1.5-.06l-.3 7.5a.75.75 0 1 0 1.5.06l.3-7.5Z" clip-rule="evenodd" /></svg>
                                    </button>
                                </div>
                            </template>

                            <template x-if="n.type === 'position'">
                                <div class="og-boxes">
                                    <template x-for="(b, bi) in n.boxes" :key="bi">
                                        <div class="og-box">
                                            <div class="og-box-title">
                                                <template x-if="editing"><span><input class="og-in" x-model="b.title" x-bind:size="wide(b.title, 10)" placeholder="Position" maxlength="120"><button type="button" class="og-x" x-show="n.boxes.length > 1" x-on:click.stop="n.boxes.splice(bi, 1)" title="Remove this box">×</button></span></template>
                                                <template x-if="! editing"><span x-text="b.title"></span></template>
                                            </div>
                                            <div class="og-box-name">
                                                <template x-if="editing && ! names(b)"><input class="og-in" x-model="b.name" x-bind:size="wide(b.name, 10)" placeholder="Name" maxlength="120"></template>
                                                <template x-if="! editing || names(b)"><span class="og-staff" x-text="names(b) || b.name || '—'"></span></template>
                                                <template x-if="editing && names(b)"><span class="og-staff-note">From Users</span></template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <template x-if="n.type === 'department'">
                                <table class="og-dept">
                                    <thead><tr><th colspan="2">
                                        <template x-if="editing"><input class="og-in" x-model="n.title" x-bind:size="wide(n.title, 14)" placeholder="Department" maxlength="120"></template>
                                        <template x-if="! editing"><span x-text="n.title || '—'"></span></template>
                                    </th></tr></thead>
                                    <template x-for="(g, gi) in n.groups" :key="gi">
                                        <tbody>
                                            <tr class="og-group" x-show="editing || g.name"><td colspan="2">
                                                <template x-if="editing"><span><input class="og-in" x-model="g.name" x-bind:size="wide(g.name, 14)" placeholder="Group" maxlength="120"><button type="button" class="og-x" x-on:click.stop="n.groups.splice(gi, 1)" title="Remove group">×</button></span></template>
                                                <template x-if="! editing"><span x-text="g.name"></span></template>
                                            </td></tr>
                                            <template x-for="(m, mi) in g.members" :key="mi">
                                                <tr>
                                                    <td>
                                                        <template x-if="editing && ! names(m)"><input class="og-in" x-model="m.name" x-bind:size="wide(m.name, 12)" placeholder="Name" maxlength="120"></template>
                                                        <template x-if="! editing || names(m)"><span class="og-staff" x-text="names(m) || m.name || '—'"></span></template>
                                                        <template x-if="editing && names(m)"><span class="og-staff-note">From Users</span></template>
                                                    </td>
                                                    <td>
                                                        <template x-if="editing"><span><input class="og-in" x-model="m.title" x-bind:size="wide(m.title, 12)" placeholder="Position" maxlength="120"><button type="button" class="og-x" x-on:click.stop="g.members.splice(mi, 1)" title="Remove person">×</button></span></template>
                                                        <template x-if="! editing"><span x-text="m.title"></span></template>
                                                    </td>
                                                </tr>
                                            </template>
                                            <tr class="og-add" x-show="editing"><td colspan="2"><button type="button" x-on:click.stop="g.members.push({ id: uid(), name: '', title: '' })">+ Person</button></td></tr>
                                        </tbody>
                                    </template>
                                    <tbody x-show="editing"><tr class="og-add"><td colspan="2"><button type="button" x-on:click.stop="n.groups.push({ name: '', members: [{ id: uid(), name: '', title: '' }] })">+ Group</button></td></tr></tbody>
                                </table>
                            </template>

                            <template x-if="editing"><button type="button" class="og-dot" x-on:click.stop="dot(n)" title="Draw a line from here"></button></template>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
