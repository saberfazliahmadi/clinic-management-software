<?php
namespace Tests;

use App\Http\Middleware\VerifyCsrfToken;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Testing\TestResponse;

/**
 * Uses the forms of a rendered page as a browser does: the address, the method and the hidden fields all come from the HTML.
 */
trait SubmitsPageForms
{
    /**
     * Laravel skips the CSRF check in tests, this turns it on.
     */
    protected function checkCsrfTokens(): void
    {
        $this->app->bind(VerifyCsrfToken::class , function ($app)
        {
            return new class($app , $app['encrypter']) extends VerifyCsrfToken
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            };
        });
    }

    /**
     * Of every group of radio buttons in the form, the last one counts as selected.
     *
     * @param array $fields what the user selected or typed instead
     */
    protected function pressButton(TestResponse $page , string $button_xpath , array $fields = []): TestResponse
    {
        $dom    = $this->parsePage($page);
        $button = $this->findOne($dom , $button_xpath);
        $form   = $this->findOne($dom , $button->hasAttribute('form') ? '//form[@id="'.$button->getAttribute('form').'"]' : $button_xpath.'/ancestor::form');
        $this->assertSame(0 , $dom->query('ancestor::form' , $form)->length , 'Browsers ignore a form inside another form');

        $body = [];
        foreach ( $dom->query('.//input[@type="hidden" or @type="radio"]' , $form) as $input )
        {
            $body[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        return $this->from($this->app['url']->full())->call(
            strtoupper($form->getAttribute('method')) ,
            $button->getAttribute('formaction') ?: $form->getAttribute('action') ,
            $fields + $body
        );
    }

    protected function parsePage(TestResponse $page): DOMXPath
    {
        $document = new DOMDocument();
        // The parser does not know HTML 5 tags and reports them
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($page->assertOk()->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    private function findOne(DOMXPath $dom , string $xpath): DOMElement
    {
        $elements = $dom->query($xpath);
        $this->assertSame(1 , $elements->length , 'Elements on the page for '.$xpath);

        return $elements->item(0);
    }
}
