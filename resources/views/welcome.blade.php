@extends('layouts.marketing', ['centerMain' => true])

@section('meta_description', __('Review Xero expenses with your team, match receipts to purchases automatically, and work through both with Claude.'))

@section('content')
    <div
        class="animate-luxury-reveal rounded-2xl border border-white/[0.08] bg-white/[0.04] p-8 shadow-[0_0_0_1px_rgba(196,165,116,0.12),0_25px_80px_-20px_rgba(0,0,0,0.65)] backdrop-blur-xl sm:p-10 lg:rounded-3xl lg:p-12 [animation-delay:80ms] [animation-fill-mode:both]"
    >
        <p
            class="text-[0.65rem] font-semibold uppercase tracking-[0.35em] text-gold-bright/90"
        >
            {{ __('Built for Xero') }}
        </p>
        <h1
            class="mt-4 font-display text-3xl font-medium leading-[1.15] tracking-tight text-champagne sm:text-4xl lg:text-5xl"
        >
            {{ __('Review expenses your whole team can trust') }}
        </h1>
        <p class="mt-6 max-w-2xl text-base leading-relaxed text-champagne/75">
            {{ __('Pull bank spend and accounts-payable lines from Xero, match receipts to purchases, keep reviews and notes in one place, and jump back to Xero when you need the source transaction. Admins connect organisations; everyone else joins by invitation.') }}
        </p>

        <div
            class="mt-8 flex flex-wrap gap-2 text-[0.7rem] font-semibold uppercase tracking-[0.2em] text-champagne/55"
            aria-label="{{ __('Highlights') }}"
        >
            <span
                class="rounded-full border border-white/10 bg-white/[0.03] px-3 py-1.5 text-champagne/70"
            >{{ __('Sign in with Xero') }}</span>
            <span
                class="rounded-full border border-white/10 bg-white/[0.03] px-3 py-1.5 text-champagne/70"
            >{{ __('Roles & invitations') }}</span>
            <span
                class="rounded-full border border-white/10 bg-white/[0.03] px-3 py-1.5 text-champagne/70"
            >{{ __('Receipt matching') }}</span>
            <span
                class="rounded-full border border-white/10 bg-white/[0.03] px-3 py-1.5 text-champagne/70"
            >{{ __('Works with Claude') }}</span>
        </div>

        <ul
            class="mt-10 grid gap-8 text-sm leading-relaxed text-champagne/70 lg:grid-cols-3 lg:gap-0 lg:divide-x lg:divide-white/10"
        >
            <li class="lg:pr-8">
                <span class="font-display text-3xl font-medium tabular-nums text-gold" aria-hidden="true">01</span>
                <p class="mt-3">
                    {{ __('Sign in with Xero—no app password. New teammates accept an email invite and use the same email in Xero.') }}
                </p>
            </li>
            <li class="lg:px-8">
                <span class="font-display text-3xl font-medium tabular-nums text-gold" aria-hidden="true">02</span>
                <p class="mt-3">
                    {{ __('An admin connects each organisation from the dashboard so the app can sync accounts, contacts, and expense lines.') }}
                </p>
            </li>
            <li class="lg:pl-8">
                <span class="font-display text-3xl font-medium tabular-nums text-gold" aria-hidden="true">03</span>
                <p class="mt-3">
                    {{ __('Open an organisation, filter and sort lines, update review state, and follow deep links into Xero when you need context.') }}
                </p>
            </li>
        </ul>

        <p class="mt-10 border-t border-white/10 pt-8 text-sm text-champagne/50">
            {{ __('You will need Xero API credentials and a matching redirect URI in your environment before connecting tenants.') }}
        </p>

        <div class="mt-8 flex flex-wrap items-center gap-4">
            @auth
                <a
                    href="{{ url('/dashboard') }}"
                    class="inline-flex items-center justify-center rounded-full bg-gradient-to-b from-gold-bright to-gold px-8 py-3 text-sm font-semibold text-ink shadow-lg shadow-gold/20 transition hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-gold-bright focus-visible:ring-offset-2 focus-visible:ring-offset-ink"
                >
                    {{ __('Go to dashboard') }}
                </a>
            @else
                <a
                    href="{{ route('login') }}"
                    class="inline-flex items-center justify-center rounded-full bg-gradient-to-b from-gold-bright to-gold px-8 py-3 text-sm font-semibold text-ink shadow-lg shadow-gold/20 transition hover:brightness-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-gold-bright focus-visible:ring-offset-2 focus-visible:ring-offset-ink"
                >
                    {{ __('Sign in with Xero') }}
                </a>
            @endauth
        </div>
    </div>

    <div class="mt-8 grid animate-luxury-reveal gap-8 lg:grid-cols-2 [animation-delay:160ms] [animation-fill-mode:both]">
        <section
            aria-labelledby="receipts"
            class="flex flex-col rounded-2xl border border-white/[0.08] bg-white/[0.04] p-8 backdrop-blur-xl sm:p-10 lg:rounded-3xl"
        >
            <p class="text-[0.65rem] font-semibold uppercase tracking-[0.35em] text-gold-bright/90">
                {{ __('Receipts') }}
            </p>
            <h2 id="receipts" class="mt-4 font-display text-2xl font-medium leading-tight text-champagne sm:text-3xl">
                {{ __('Every receipt on the right purchase') }}
            </h2>
            <p class="mt-4 text-sm leading-relaxed text-champagne/75">
                {{ __('Upload a receipt or forward it by email. The app reads it and finds the purchase it belongs to.') }}
            </p>
            <ul class="mb-8 mt-6 space-y-3 text-sm leading-relaxed text-champagne/70">
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Reads the supplier, date, taxes, total and line items from PDFs and photos.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Suggests the matching spend or bill by amount, supplier, date and invoice number.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Warns about possible duplicates and totals that don’t add up.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Shows which purchases still have no receipt.') }}</span>
                </li>
            </ul>
            <p class="mt-auto border-t border-white/10 pt-6 text-sm leading-relaxed text-champagne/60">
                {{ __('The app never attaches a receipt in Xero on its own.') }}
            </p>
        </section>
        <section
            aria-labelledby="assistant"
            class="flex flex-col rounded-2xl border border-white/[0.08] bg-white/[0.04] p-8 backdrop-blur-xl sm:p-10 lg:rounded-3xl"
        >
            <p class="text-[0.65rem] font-semibold uppercase tracking-[0.35em] text-gold-bright/90">
                {{ __('Claude') }}
            </p>
            <h2 id="assistant" class="mt-4 font-display text-2xl font-medium leading-tight text-champagne sm:text-3xl">
                {{ __('Ask Claude to do the legwork') }}
            </h2>
            <p class="mt-4 text-sm leading-relaxed text-champagne/75">
                {{ __('Connect Claude to your expenses through a secure connector (MCP), then ask in plain language.') }}
            </p>
            <ul class="mb-8 mt-6 space-y-3 text-sm leading-relaxed text-champagne/70">
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Search expenses, get totals and work through a month-end review.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Find missing receipts. With your email connected to Claude too, it can look for them there.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Mark lines as reviewed, add notes, flag costs to invoice and attach receipts.') }}</span>
                </li>
                <li class="flex gap-3">
                    <span class="text-gold" aria-hidden="true">&ndash;</span>
                    <span>{{ __('Changes sent to Xero are previewed first.') }}</span>
                </li>
            </ul>
            <p class="mt-auto border-t border-white/10 pt-6 text-sm leading-relaxed text-champagne/60">
                {{ __('Off until an admin turns it on, with a choice of read-only or full access. Requires a Claude Team plan set not to train on your data.') }}
            </p>
        </section>
    </div>
@endsection
