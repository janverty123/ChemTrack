<div class="space-y-4" style="font-size: 0.875rem; line-height: 1.5;">
    <p>Student records are never deleted. Please check these effects before saving.</p>
    @if($edits !== [])<p>Activities with student work will change for everyone.</p>@endif
    @foreach($edits as $edit)
        <div>
            <p><strong>{{ $edit['title'] }}</strong> (Cycle {{ $edit['cycle'] }}) &middot; {{ $edit['students'] }} {{ \Illuminate\Support\Str::plural('student', $edit['students']) }} with work</p>
            <ul style="list-style: disc; padding-left: 1.25rem;">
                @foreach($edit['notes'] as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endforeach
    @if($additions !== [])
        <div>
            <p><strong>New activities</strong></p>
            <ul style="list-style: disc; padding-left: 1.25rem;">
                @foreach($additions as $note)
                    <li>{{ $note }}</li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
