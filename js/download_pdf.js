/**
 * Oxygen Payment Js code for handling modal windows of payment
 *
 * @package Oxygen Payments
 * @version 1.0.42
 * @author Oxygen
 * @since 1.0.0
 *
 * This file handle oxygen payment window
 */


jQuery( document ).ready(

    function ( $ ) {

        $(".download_pdf_orders").on('click', function (e) {

            e.stopPropagation();

            let document_id = $(this).attr("id");
            var classList = $(this).attr('class').split(/\s+/);
            var doctype = '';

            classList.forEach(function (className) {
                if (className.startsWith('doctype_')) {
                    doctype = className.split('_')[1];
                }
            });

            const $this = $(this);

            $this.children('.loader_pdf').addClass('loading_pdf_download');
            $this.css('opacity', '.5');

            $.ajax({
                type: 'POST',
                url: download_pdf_action.ajax_url,
                data: {
                    action: 'download_pdf_action',
                    document_id: document_id,
                    doctype : doctype
                },
                success: function(response) {

                    var data = response['data'];

                    if (data !== undefined && data['message'] === undefined && data.startsWith("http")) { // Ensure it's a URL

                        var downloadLink = document.createElement('a');
                        let document_name = data.split('/').pop();

                        downloadLink.href = data;

                        if(document_name !== null && document_name !== '') {
                            downloadLink.download = document_name;
                        }else{
                            displayAdminNotice('Document has no name', 'error');
                        }

                        document.body.appendChild(downloadLink);
                        downloadLink.click();
                        displayAdminNotice('PDF document file downloaded successfully.', 'success');
                        document.body.removeChild(downloadLink);

                        $this.children('.loader_pdf').removeClass('loading_pdf_download');
                        $this.css('opacity','1');

                        setTimeout(function(){
                            delete_pdf_after_download(document_name);
                        }, 500);

                        $('.notice.pdf_downloaded').delay(2000).hide('slow'); /* auto remove notice */

                    } else {

                        if(data !== undefined && data['message'] !== '') {
                            displayAdminNotice(data['message'], 'error');
                        }else{
                            $this.children('.loader_pdf').removeClass('loading_pdf_download');
                            $this.css('opacity','1');
                        }
                    }
                },
                error: function() {
                    displayAdminNotice('An error occurred while downloading the file.', 'error');
                }
            });
        });

        function delete_pdf_after_download(document_name){

            if(document_name !== ''){

                $.ajax({
                    type: 'POST',
                    url: download_pdf_action.ajax_url,
                    data: {
                        action: 'delete_pdf_after_downloading',
                        document_name: document_name
                    },
                    success: function(response) {

                        if(response){
                            var data = response['data'];

                            if (data.hasOwnProperty('message')) {
                                displayAdminNotice(data['message'], 'success');
                            }
                        }

                    }
                });

            }
        }

        function displayAdminNotice(message, type = 'success') {

            let noticeClass = (type === 'error') ? 'notice-error' : 'notice-success';

            let notice = $(`
                <div class="notice ${noticeClass} is-dismissible pdf_downloaded">
                    <p>${message}</p>
                    <button type="button" class="notice-dismiss"></button>
                </div>
            `);

            $('.wrap ul:first').before(notice);

            notice.on('click', '.notice-dismiss', function() {
                notice.remove();
            });
        }
    }
);