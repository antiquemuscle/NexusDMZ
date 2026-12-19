Order {{ $orderId }}{{ $sentFrom ? ' (from '.$sentFrom.')' : '' }} has lines waiting for review in Command Center:

@foreach ($lines as $l)
- {{ $l['school'] ?? 'Unknown school' }}{{ $l['course'] ? ', '.$l['course'] : '' }}{{ $l['email'] ? ', '.$l['email'] : '' }}: {{ $l['reason'] }}
@endforeach

Nothing more is sent for these lines until they are corrected and resubmitted, sent again by the platform, or rejected.
