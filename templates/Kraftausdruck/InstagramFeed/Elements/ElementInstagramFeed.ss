<%-- vite 'src/css/instafeed.css', 'src/css/swiper.css', 'src/js/swiper.js' --%>
<%-- $InstagramFeed.Profile.username --%>
<%-- include App/Includes/ElementTitle --%>
<% if $HTML %><div class="typography">{$HTML}</div><% end_if %>
<% if $InstagramFeed.Media %>
	<div class="instafeed swiper" data-id="{$ID}" id="multiple-swiper-{$ID}">
		<div class="swiper-wrapper multiple">
			<% loop $InstagramFeed.Media %>
				<% if $media_type == "CAROUSEL_ALBUM" %>
					<% if $ValidChildren.Count >= 1 %>
						<div class="swiper-slide">
							<div class="swiper swiper-v" data-id="{$Pos}" id="insta-swiper-{$Pos}">
								<div class="swiper-wrapper">
					<% end_if %>
					<% loop $ValidChildren %><%-- per default we show just one - may just incrase limit? --%>
						<a class="swiper-slide $media_type.LowerCase" href="$permalink?img_index={$SortOrder}" target="_blank" rel="noopener" aria-label="<% if $Up.caption %>$Up.caption.LimitCharacters(80)<% else %><%t Kraftausdruck\InstagramFeed\Elements\ElementInstagramFeed.OpenOnInstagram 'Open on Instagram' %><% end_if %>">
							<figure>
								<% if $media_type == "VIDEO" %>
									<video muted poster="$ThumbnailFile.ScaleMaxHeight(1000).URL" autoplay loop playsinline>
										<source src="$media_url" type="video/mp4">
									</video>
								<% else_if $media_type == "IMAGE" %>
									<img loading="lazy" width="$MediaFile.ScaleMaxHeight(500).Width()" height="$MediaFile.ScaleMaxHeight(500).Height()" src="$MediaFile.ScaleMaxHeight(500).URL" srcset="$MediaFile.ScaleMaxHeight(500).URL 1x, $MediaFile.ScaleMaxHeight(1000).URL 2x" alt="$Up.caption" />
								<% end_if %>
								<figcaption>
									{$Up.caption}
									<span data-icon="instagram"></span>
								</figcaption>
							</figure>
						</a>
					<% end_loop %>
					<% if $ValidChildren.Count >= 1 %>
								</div>
								<div class="swiper-pagination vertical" id="insta-vertical-swiper-pagination{$Pos}"></div>
							</div>
						</div>
					<% end_if %>
				<% else %>
				    <a class="swiper-slide $media_type.LowerCase" href="$permalink" target="_blank" rel="noopener" aria-label="<% if $caption %>$caption.LimitCharacters(80)<% else %><%t Kraftausdruck\InstagramFeed\Elements\ElementInstagramFeed.OpenOnInstagram 'Open on Instagram' %><% end_if %>">
						<figure>
							<% if $media_type == "VIDEO" %>
								<video muted poster="$ThumbnailFile.ScaleMaxHeight(1000).URL" autoplay loop playsinline>
									<source src="$media_url" type="video/mp4">
								</video>
							<% else_if $media_type == "IMAGE" %>
								<img loading="lazy" width="$MediaFile.ScaleMaxHeight(500).Width()" height="$MediaFile.ScaleMaxHeight(500).Height()" src="$MediaFile.ScaleMaxHeight(500).URL" srcset="$MediaFile.ScaleMaxHeight(500).URL 1x, $MediaFile.ScaleMaxHeight(1000).URL 2x" alt="$caption" />
							<% end_if %>
							<figcaption>{$caption}<span data-icon="instagram"></span></figcaption>
						</figure>
					</a>
				<% end_if %>
			<% end_loop %>
		</div>
	</div>
<% end_if %>
