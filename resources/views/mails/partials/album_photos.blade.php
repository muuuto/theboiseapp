{{-- Three small photos under an album's cover, inside the email itself (see MailPhotos) --}}
<tr>
    <td style="padding: 4px 0 0;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="table-layout: fixed;">
            <tr>
                @foreach ($photos as $photo)
                    <td width="33.33%" style="padding: 0 {{ $loop->last ? 0 : 2 }}px 0 {{ $loop->first ? 0 : 2 }}px;">
                        <a href="{{ url('/listings/' . $listing->id) }}">
                            <img src="{{ $message->embedData($photo, 'photo-' . $listing->id . '-' . $loop->iteration . '.jpg', 'image/jpeg') }}" width="180" alt="" style="display: block; width: 100%; height: auto; border: 0;">
                        </a>
                    </td>
                @endforeach
            </tr>
        </table>
    </td>
</tr>
