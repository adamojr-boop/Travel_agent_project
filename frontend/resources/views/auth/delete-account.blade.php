<x-layout>
    <div class="container py-4">
        <div class="card ragsy-card p-4 shadow-sm">
            <h1 class="h3">Elimina account</h1>
            <p>Questa operazione elimina definitivamente l'account, le chat, gli itinerari e i fornitori associati.</p>
            <p>Le copie nei backup e i dati eventualmente conservati dai servizi esterni richiedono una gestione separata.</p>

            @if ($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('account.destroy') }}">
                @csrf
                @method('DELETE')
                <div class="mb-3">
                    <label for="password" class="form-label fw-bold">Conferma la password</label>
                    <input id="password" type="password" name="password" class="form-control" autocomplete="current-password" required>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="{{ route('chat.index') }}" class="btn btn-outline-secondary">Annulla</a>
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Eliminare definitivamente account e dati associati?')">Elimina definitivamente</button>
                </div>
            </form>
        </div>
    </div>
</x-layout>
