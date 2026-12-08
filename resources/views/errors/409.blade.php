<x-error-page code="409" title="This page is out of date" :message="$exception->getMessage() ?: 'Something changed while this page was open. Go back, reload the page and try again.'">
    <a class="secondary" href="/learn">Back to my learning</a>
</x-error-page>
