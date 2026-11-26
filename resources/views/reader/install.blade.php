<x-layouts.app title="Audira Reader for Excel">
    <x-page-header title="Audira Reader for Excel" subtitle="Open, save and sign off working papers without leaving Excel." />
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="card lg:col-span-2">
            <div class="card-header"><h2 class="card-title">Install for your whole firm (recommended)</h2></div>
            <div class="card-body space-y-3 text-sm text-ink-700">
                <ol class="list-decimal space-y-2 pl-5">
                    <li>Download the add-in manifest below.</li>
                    <li>Your Microsoft 365 administrator opens the <strong>Microsoft 365 admin centre → Settings → Integrated apps → Upload custom apps</strong>, chooses <em>Office Add-in</em> and uploads the manifest.</li>
                    <li>Assign it to the audit staff who use AUDIRA. It appears on Excel's <strong>Home</strong> tab as <strong>Audira Reader</strong>, usually within a few hours.</li>
                </ol>
                <a href="{{ $manifestUrl }}" class="btn-primary">Download manifest</a>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h2 class="card-title">Requirements</h2></div>
            <div class="card-body space-y-2 text-sm text-ink-600">
                <p>Excel for Microsoft 365 or Excel 2019+ on Windows or Mac, or Excel on the web.</p>
                <p>Workbooks must be .xlsx. Other file types stay in the browser.</p>
            </div>
        </div>
        <div class="card lg:col-span-2">
            <div class="card-header"><h2 class="card-title">Try it on one computer</h2></div>
            <div class="card-body space-y-2 text-sm text-ink-700">
                <p><strong>Excel on the web or Microsoft 365:</strong> Home → Add-ins → More add-ins → My add-ins → <em>Upload my add-in</em>, then choose the manifest.</p>
                <p><strong>Excel for Windows (shared-folder catalog):</strong> put the manifest in a shared network folder, add that folder under File → Options → Trust Center → Trust Center Settings → Trusted Add-in Catalogs, restart Excel, then Home → Add-ins → Shared folder.</p>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h2 class="card-title">How editing works</h2></div>
            <div class="card-body space-y-2 text-sm text-ink-600">
                <p><strong>Edit</strong> checks the workbook out to you so nobody else can upload over your work.</p>
                <p><strong>Save to AUDIRA</strong> adds a new version. It is scanned for malware, and sign-offs on linked papers have to be done again.</p>
                <p>An edit lock ends on its own after {{ config('audira.reader.checkout_hours') }} hours.</p>
            </div>
        </div>
    </div>
</x-layouts.app>
