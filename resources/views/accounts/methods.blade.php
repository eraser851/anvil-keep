{{--
    "How sales take lots" on an investment account's edit page (Keep 0.5, plan section D,
    step 8): each security it has activity in, and its method. It changes freely until the
    holding's first sale in the account fixes it (Keep's own rule, not a tax rule).
      account  the investment account
      methods  AccountController::holdingMethods()
--}}
<section class="panel" id="methods" aria-labelledby="methods-title">
    <div class="panel-heading"><div><p class="eyebrow">Investments</p><h2 id="methods-title">How sales take lots</h2><p class="muted small">First in, first out unless you choose otherwise. Once a holding has a sale here, its method stays: this is Keep's own rule, to keep the record simple, not a tax rule.</p></div></div>
    @error('methods')
        <div class="notice danger" role="alert"><strong>That didn't work</strong>{{ $message }}</div>
    @enderror
    @if ($methods === [])
        <p class="muted">No activity in this account yet. Each security's method can be set here once it has some.</p>
    @else
        <form class="stack" method="post" action="{{ route('accounts.methods', $account) }}" novalidate>
            @csrf
            @method('PUT')
            <div class="table-wrap" role="region" aria-labelledby="methods-cap" tabindex="0">
                <table class="method-table two-line">
                    <caption id="methods-cap" class="visually-hidden">Each security's lot method in {{ $account->name }}</caption>
                    <thead><tr><th scope="col">Security</th><th scope="col">Method</th></tr></thead>
                    <tbody>
                        @foreach ($methods as $m)
                            <tr>
                                <th scope="row"><span class="sym">{{ $m['security']->symbol }}</span><span class="sec-name">{{ $m['security']->name }}</span></th>
                                <td class="wide-cell">
                                    @if ($m['fixed'])
                                        {{ ucfirst(App\Invest\HoldingMethods::words($m['method'])) }} <span class="label-note">Fixed by its first sale here.</span>
                                    @else
                                        <label class="visually-hidden" for="method-{{ $m['security']->id }}">How sales of {{ $m['security']->symbol }} take lots</label>
                                        <select id="method-{{ $m['security']->id }}" name="method[{{ $m['security']->id }}]">
                                            <option value="fifo" @selected($m['method'] === App\Invest\LotMethod::Fifo)>First in, first out</option>
                                            <option value="chosen" @selected($m['method'] === App\Invest\LotMethod::Chosen)>Chosen lots</option>
                                            @if ($m['average'])
                                                <option value="average" @selected($m['method'] === App\Invest\LotMethod::Average)>Average cost</option>
                                            @endif
                                        </select>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="form-actions"><button type="submit" class="button secondary">Save methods</button></div>
        </form>
    @endif
</section>
