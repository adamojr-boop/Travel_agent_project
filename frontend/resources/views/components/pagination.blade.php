@props(['paginator'])

@if ($paginator->hasPages())
    <nav class="d-flex justify-content-center align-items-center gap-3 mt-4" aria-label="Paginazione">
        <button type="button" class="btn btn-outline-secondary btn-sm" wire:click="previousPage" @disabled($paginator->onFirstPage())>
            Precedente
        </button>
        <span>Pagina {{ $paginator->currentPage() }} di {{ $paginator->lastPage() }}</span>
        <button type="button" class="btn btn-outline-secondary btn-sm" wire:click="nextPage" @disabled(! $paginator->hasMorePages())>
            Successiva
        </button>
    </nav>
@endif
